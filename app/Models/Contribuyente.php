<?php

namespace App\Models;

use App\Sri\Certificados\CertificadoAbierto;
use App\Sri\Certificados\LectorPkcs12;
use App\Sri\Enums\EstadoVinculacion;
use App\Sri\Enums\RegimenRimpe;
use App\Sri\Exceptions\CertificadoInvalido;
use App\Sri\Exceptions\DatoInvalido;
use App\Sri\Ride\LogoRide;
use App\Sri\ValueObjects\CertificadoFirma;
use App\Sri\ValueObjects\LeyendasEmisor;
use Database\Factories\ContribuyenteFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use SensitiveParameter;

/**
 * Emisor de comprobantes electrónicos: dueño del RUC, del certificado de
 * firma y del logo. Agrupa usuarios y pertenece a un plan.
 *
 * @property int $id
 * @property string $uuid
 * @property string $ruc
 * @property string $razon_social
 * @property string|null $nombre_comercial
 * @property string|null $dir_matriz
 * @property string|null $agente_retencion_resolucion nº de resolución, sin ceros a la izquierda (Anexo 21)
 * @property string|null $contribuyente_especial_resolucion nº de resolución (Tabla 11, fila 8)
 * @property RegimenRimpe|null $regimen_rimpe null = régimen general (Anexo 22)
 * @property string|null $gran_contribuyente_resolucion nº de resolución de calificación (Anexo 24)
 * @property string|null $logo_path
 * @property string|null $certificado_p12 base64 del .p12 (cifrado en reposo)
 * @property string|null $certificado_clave (cifrada en reposo)
 * @property string|null $certificado_titular
 * @property string|null $certificado_emisor
 * @property Carbon|null $certificado_valido_hasta
 * @property int|null $plan_id
 * @property int|null $partner_id
 * @property int|null $limite_mensual sublímite dentro de la cuota pool del partner
 * @property string|null $cuota_avisada_periodo aaaa-mm del último aviso de consumo de cuota
 * @property int|null $cuota_avisada_umbral último umbral avisado (%) en ese mes
 * @property int|null $cuota_avisada_sobre cuota del plan vigente cuando se avisó
 * @property string|null $sublimite_avisado_periodo aaaa-mm del último aviso al partner de consumo del sublímite
 * @property int|null $sublimite_avisado_umbral último umbral del sublímite avisado (%) en ese mes
 * @property int|null $sublimite_avisado_sobre valor del sublímite cuando se avisó
 * @property-read Plan|null $plan
 * @property-read Partner|null $partner
 */
class Contribuyente extends Model
{
    /** @use HasFactory<ContribuyenteFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'contribuyentes';

    protected $guarded = [];

    protected $hidden = ['certificado_p12', 'certificado_clave'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Quiénes reciben las notificaciones del contribuyente. Hoy, todos sus
     * usuarios (cualquiera puede resolver lo que se le notifica); si
     * llegan roles, el filtro va aquí.
     *
     * @return Collection<int, User>
     */
    public function destinatariosDeNotificaciones(): Collection
    {
        return $this->users()->get();
    }

    /**
     * @return HasMany<Comprobante, $this>
     */
    public function comprobantes(): HasMany
    {
        return $this->hasMany(Comprobante::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<Partner, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /**
     * @return HasMany<Vinculacion, $this>
     */
    public function vinculaciones(): HasMany
    {
        return $this->hasMany(Vinculacion::class);
    }

    /**
     * @return HasMany<Vinculacion, $this>
     */
    public function vinculacionesPendientes(): HasMany
    {
        return $this->vinculaciones()->where('estado', EstadoVinculacion::Pendiente);
    }

    public function tieneCertificado(): bool
    {
        return $this->certificado_p12 !== null && $this->certificado_clave !== null;
    }

    /**
     * Valida y guarda el certificado: la clave debe abrir el .p12 y el
     * certificado debe estar vigente. Persiste también los metadatos
     * (titular, emisor, vencimiento) para el panel.
     *
     * @throws DatoInvalido si el base64 es inválido
     * @throws CertificadoInvalido si la clave es incorrecta, el archivo no
     *                             es un .p12 o el certificado está vencido
     */
    public function guardarCertificado(string $p12Base64, #[SensitiveParameter] string $clave): CertificadoAbierto
    {
        $certificado = CertificadoFirma::desdeBase64($p12Base64, $clave);

        $abierto = app(LectorPkcs12::class)->abrir($certificado);

        if ($abierto->vencido()) {
            throw CertificadoInvalido::vencido($abierto->validoHasta);
        }

        $this->update([
            'certificado_p12' => $p12Base64,
            'certificado_clave' => $clave,
            'certificado_titular' => $abierto->titular,
            'certificado_emisor' => $abierto->emisor,
            'certificado_valido_hasta' => $abierto->validoHasta,
        ]);

        return $abierto;
    }

    /**
     * Guarda el logo del RIDE, reemplazando el anterior.
     *
     * El nombre lleva una huella del contenido: cambia con cada logo, así
     * que invalida por sí solo los RIDE cacheados y la caché del navegador.
     */
    public function guardarLogo(LogoRide $logo): void
    {
        $ruta = "logos/{$this->uuid}-".substr(hash('sha256', $logo->png), 0, 12).'.png';

        Storage::put($ruta, $logo->png);

        $anterior = $this->logo_path;
        $this->update(['logo_path' => $ruta]);

        if ($anterior !== null && $anterior !== $ruta) {
            Storage::delete($anterior);
        }
    }

    public function quitarLogo(): void
    {
        if ($this->logo_path === null) {
            return;
        }

        Storage::delete($this->logo_path);
        $this->update(['logo_path' => null]);
    }

    /**
     * Designaciones que el pipeline imprime como leyenda en cada comprobante.
     */
    public function leyendasEmisor(): LeyendasEmisor
    {
        return new LeyendasEmisor(
            agenteRetencion: $this->agente_retencion_resolucion,
            contribuyenteEspecial: $this->contribuyente_especial_resolucion,
            regimenRimpe: $this->regimen_rimpe,
            granContribuyente: $this->gran_contribuyente_resolucion,
        );
    }

    public function certificadoFirma(): CertificadoFirma
    {
        if (! $this->tieneCertificado()) {
            throw new \RuntimeException('El contribuyente no tiene un certificado de firma configurado.');
        }

        return CertificadoFirma::desdeBase64(
            (string) $this->certificado_p12,
            (string) $this->certificado_clave,
        );
    }

    /**
     * Comprobantes emitidos en el mes calendario en curso (para la cuota).
     */
    public function emisionesDelMes(): int
    {
        return $this->comprobantes()
            ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->count();
    }

    /**
     * Un contribuyente gestionado por un partner consume la cuota pool del
     * partner (acotada por su sublímite propio, si lo tiene); uno directo,
     * la de su plan. Sin plan ni partner no hay cuota (uso interno).
     */
    public function agotoCuotaMensual(): bool
    {
        $partner = $this->partner;

        if ($partner !== null) {
            return $this->agotoSublimite() || $partner->agotoCuotaMensual();
        }

        $plan = $this->plan;

        return $plan !== null && $this->emisionesDelMes() >= $plan->cuota_mensual;
    }

    /**
     * Gestionado que agotó el sublímite mensual que le fijó su partner,
     * aunque el pool del partner tenga espacio.
     */
    public function agotoSublimite(): bool
    {
        return $this->partner_id !== null
            && $this->limite_mensual !== null
            && $this->emisionesDelMes() >= $this->limite_mensual;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'certificado_p12' => 'encrypted',
            'certificado_clave' => 'encrypted',
            'certificado_valido_hasta' => 'datetime',
            'regimen_rimpe' => RegimenRimpe::class,
        ];
    }
}
