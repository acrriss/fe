<?php

namespace App\Sri\Cuota;

use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\WebhookEndpoint;
use App\Notifications\CuotaDelPartnerPorAgotarse;
use App\Notifications\CuotaPorAgotarse;
use App\Notifications\SublimitePorAgotarse;
use App\Sri\Enums\EventoWebhook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Tras registrar una emisión, avisa cuando el consumo del mes cruza un
 * umbral de la cuota (80 % y 100 % por defecto). Al 100 % la siguiente
 * emisión responde 429: el aviso al 80 % deja margen para actuar.
 *
 *  - Contribuyente directo con plan: se avisa a sus usuarios (campana y
 *    correo).
 *  - Contribuyente gestionado: consume la cuota pool de su partner, así
 *    que se avisa al partner (campana, correo y webhook
 *    cuota.por_agotarse). Agotar el pool detiene a TODOS sus clientes.
 *    Si además el partner le fijó un sublímite (limite_mensual), se le
 *    avisa también de ese consumo (cuota.sublimite_por_agotarse): agotarlo
 *    detiene solo a ese contribuyente, aunque el pool tenga espacio.
 *
 * Cada umbral se avisa una sola vez por mes. El UPDATE condicional sobre
 * `cuota_avisada_*` (o `sublimite_avisado_*`) lo garantiza aun con
 * emisiones simultáneas: solo la petición que logra subir el umbral
 * avisado notifica. Si el partner cambia el sublímite, los umbrales se
 * vuelven a avisar sobre el nuevo valor.
 *
 * Costo (pendiente de escalabilidad): emisionesDelMes() hace un COUNT de
 * los comprobantes del mes en cada emisión, y en el caso del partner
 * cuenta los de todos sus gestionados (más el del propio gestionado si
 * tiene sublímite). Es el mismo conteo que ya hace agotoCuotaMensual()
 * antes de emitir, así que cada emisión cuenta dos veces. En la rama `escalabilidad`, emisionesDelMes() lee el contador
 * ConsumoMensual: al integrar, verificar que el contador ya incluye la
 * emisión recién registrada cuando corre este aviso.
 */
class AvisarConsumoDeCuota
{
    public function __invoke(Contribuyente $contribuyente): void
    {
        $partner = $contribuyente->partner;

        if ($partner !== null) {
            $this->avisarAlPartner($partner);
            $this->avisarSublimite($contribuyente, $partner);

            return;
        }

        $this->avisarAlContribuyente($contribuyente);
    }

    private function avisarAlContribuyente(Contribuyente $contribuyente): void
    {
        $plan = $contribuyente->plan;

        if ($plan === null || $plan->cuota_mensual <= 0) {
            return;
        }

        $emisiones = $contribuyente->emisionesDelMes();
        $umbral = $this->umbralAlcanzado($emisiones, $plan->cuota_mensual);

        if ($umbral === null || ! $this->registrarAviso(Contribuyente::query()->whereKey($contribuyente->id), 'cuota_avisada', $umbral)) {
            return;
        }

        Notification::send(
            $contribuyente->destinatariosDeNotificaciones(),
            new CuotaPorAgotarse($umbral, $emisiones, $plan->cuota_mensual, $plan->nombre),
        );
    }

    private function avisarAlPartner(Partner $partner): void
    {
        $cuota = $partner->cuota_mensual;

        if ($cuota === null || $cuota <= 0) {
            return;
        }

        $emisiones = $partner->emisionesDelMes();
        $umbral = $this->umbralAlcanzado($emisiones, $cuota);

        if ($umbral === null || ! $this->registrarAviso(Partner::query()->whereKey($partner->id), 'cuota_avisada', $umbral)) {
            return;
        }

        WebhookEndpoint::publicarAlPartner(EventoWebhook::CuotaPorAgotarse, $partner, null, [
            'umbral' => $umbral,
            'emisionesDelMes' => $emisiones,
            'cuotaMensual' => $cuota,
            'periodo' => now()->format('Y-m'),
            'renuevaEl' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        ]);

        $partner->notify(new CuotaDelPartnerPorAgotarse($umbral, $emisiones, $cuota));
    }

    private function avisarSublimite(Contribuyente $contribuyente, Partner $partner): void
    {
        $limite = $contribuyente->limite_mensual;

        if ($limite === null || $limite <= 0) {
            return;
        }

        $emisiones = $contribuyente->emisionesDelMes();
        $umbral = $this->umbralAlcanzado($emisiones, $limite);

        if ($umbral === null || ! $this->registrarAviso(Contribuyente::query()->whereKey($contribuyente->id), 'sublimite_avisado', $umbral, $limite)) {
            return;
        }

        WebhookEndpoint::publicarAlPartner(
            EventoWebhook::SublimitePorAgotarse,
            $partner,
            ['id' => $contribuyente->uuid, 'ruc' => $contribuyente->ruc],
            [
                'umbral' => $umbral,
                'emisionesDelMes' => $emisiones,
                'limiteMensual' => $limite,
                'periodo' => now()->format('Y-m'),
                'renuevaEl' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            ],
        );

        $partner->notify(new SublimitePorAgotarse(
            $contribuyente->uuid,
            $contribuyente->razon_social,
            $umbral,
            $emisiones,
            $limite,
        ));
    }

    /**
     * El mayor umbral configurado que el consumo ya alcanzó.
     */
    private function umbralAlcanzado(int $emisiones, int $cuota): ?int
    {
        $porcentaje = intdiv($emisiones * 100, $cuota);

        $alcanzados = array_filter(
            config()->array('sri.cuota.umbrales_aviso', [80, 100]),
            fn (mixed $umbral): bool => is_int($umbral) && $porcentaje >= $umbral,
        );

        return $alcanzados === [] ? null : max($alcanzados);
    }

    /**
     * Sube el umbral avisado del mes si todavía no llegaba a este. Devuelve
     * si esta petición fue la que lo subió. Con `$sobre` (el sublímite
     * vigente), un aviso dado sobre otro valor no cuenta: el partner cambió
     * el sublímite y los umbrales se avisan de nuevo.
     *
     * @param  Builder<Contribuyente>|Builder<Partner>  $titular
     * @param  'cuota_avisada'|'sublimite_avisado'  $marca  prefijo de las columnas del aviso
     */
    private function registrarAviso(Builder $titular, string $marca, int $umbral, ?int $sobre = null): bool
    {
        $periodo = now()->format('Y-m');

        $actualizados = $titular
            ->where(function (Builder $query) use ($marca, $periodo, $umbral, $sobre): void {
                $query->whereNull("{$marca}_periodo")
                    ->orWhere("{$marca}_periodo", '!=', $periodo)
                    ->orWhereNull("{$marca}_umbral")
                    ->orWhere("{$marca}_umbral", '<', $umbral);

                if ($sobre !== null) {
                    $query->orWhereNull("{$marca}_sobre")
                        ->orWhere("{$marca}_sobre", '!=', $sobre);
                }
            })
            ->update([
                "{$marca}_periodo" => $periodo,
                "{$marca}_umbral" => $umbral,
                ...($sobre !== null ? ["{$marca}_sobre" => $sobre] : []),
            ]);

        return $actualizados === 1;
    }
}
