<?php

namespace App\Sri\Data;

use App\Sri\Data\Concerns\RechazaClavesDesconocidas;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Exceptions\DatoInvalido;
use App\Sri\Support\Payload;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * Base de todos los comprobantes electrónicos. Cada subtipo declara su
 * TipoComprobante, del que se derivan codDoc, elemento raíz del XML y
 * versión del esquema (nunca se confía en el codDoc del payload).
 */
abstract class ComprobanteData extends Data
{
    use RechazaClavesDesconocidas;

    abstract public static function tipo(): TipoComprobante;

    /**
     * Fecha de emisión del documento (vive en el bloque info* de cada tipo).
     */
    abstract public function fechaEmision(): CarbonImmutable;

    /**
     * El bloque info* del tipo (infoFactura, infoNotaCredito…), para lo que
     * el esquema repite en todos ellos, como la leyenda de contribuyente
     * especial.
     */
    abstract public function bloqueInfo(): BloqueInfoData;

    /**
     * Importe del documento, si el tipo lo declara (la retención no tiene).
     */
    public function importeTotal(): ?string
    {
        return null;
    }

    /**
     * Formas de pago (<pagos>), en los tipos que las llevan: factura, nota
     * de débito y liquidación de compra.
     *
     * @return array<int, PagoData>
     */
    public function formasDePago(): array
    {
        return [];
    }

    /**
     * Lo que el RIDE imprime y el XML no lleva, para guardarlo junto al
     * registro: el RIDE se regenera desde el XML. Hoy, el nombre que el
     * emisor da a cada forma de pago. Null si no hay nada que guardar.
     *
     * Cada pago se guarda con su código y su total, y no solo su nombre,
     * para que {@see self::aplicarPresentacion()} compruebe que habla del
     * mismo <pago> antes de usarlo.
     *
     * @return array{pagos: list<array{formaPago: string, total: string, descripcion: string|null}>}|null
     */
    public function presentacion(): ?array
    {
        $pagos = array_values(array_map(
            fn (PagoData $pago): array => [
                'formaPago' => $pago->formaPago,
                'total' => $pago->total,
                'descripcion' => $pago->descripcion,
            ],
            $this->formasDePago(),
        ));

        $conNombre = array_filter($pagos, fn (array $pago): bool => $pago['descripcion'] !== null);

        return $conNombre === [] ? null : ['pagos' => $pagos];
    }

    /**
     * Devuelve al comprobante releído del XML lo que se guardó al emitirlo
     * ({@see self::presentacion()}). Los pagos se emparejan por posición
     * —el XML conserva el orden de los <pago>— y el nombre solo se aplica
     * si el código y el total coinciden: ante cualquier discrepancia el
     * RIDE imprime el nombre de la Tabla 24, que nunca es falso.
     *
     * @param  array<array-key, mixed>|null  $presentacion
     */
    public function aplicarPresentacion(?array $presentacion): void
    {
        $guardados = $presentacion['pagos'] ?? null;

        if (! is_array($guardados)) {
            return;
        }

        $guardados = array_values($guardados);

        foreach (array_values($this->formasDePago()) as $posicion => $pago) {
            $guardado = $guardados[$posicion] ?? null;

            if (! is_array($guardado) || $pago->descripcion !== null) {
                continue;
            }

            $descripcion = $guardado['descripcion'] ?? null;
            $esElMismoPago = ($guardado['formaPago'] ?? null) === $pago->formaPago
                && ($guardado['total'] ?? null) === $pago->total;

            if ($esElMismoPago && is_string($descripcion)) {
                $pago->descripcion = $descripcion;
            }
        }
    }

    /**
     * Las formas de pago tienen que sumar exactamente el importe del
     * documento. La ficha no lo exige y el SRI de pruebas autoriza
     * comprobantes que no cuadran, pero un documento que dice cobrar más o
     * menos de lo que vale es un error del integrador: el servicio lo
     * rechaza al emitir.
     *
     * Se comprueba sobre el payload y no al construir el DTO, para no romper
     * la relectura de un XML ya autorizado que no cuadrara (el RIDE).
     *
     * @throws DatoInvalido si no suman el importe
     */
    public function exigirQueLosPagosSumenElTotal(): void
    {
        $pagos = $this->formasDePago();
        $total = $this->importeTotal();

        if ($pagos === [] || $total === null) {
            return;
        }

        $suma = '0';

        foreach ($pagos as $pago) {
            if (! is_numeric($pago->total)) {
                throw DatoInvalido::porFormato('pagos.pago.total', 'un importe numérico', $pago->total);
            }

            $suma = bcadd($suma, $pago->total, 2);
        }

        if (! is_numeric($total)) {
            throw DatoInvalido::porFormato('importeTotal', 'un importe numérico', $total);
        }

        if (bccomp($suma, $total, 2) !== 0) {
            throw new DatoInvalido(sprintf(
                'La suma de las formas de pago (%s) no coincide con el importe total del comprobante (%s). '
                .'El servicio lo exige aunque la ficha técnica no lo pida.',
                $suma,
                bcadd($total, '0', 2),
            ));
        }
    }

    /**
     * Representación como array listo para ArrayToXml, en el orden que exige
     * la ficha técnica del SRI. Requiere que la claveAcceso ya esté asignada.
     *
     * @return array<string, mixed>
     */
    abstract public function xmlArray(): array;

    public InfoTributariaData $infoTributaria;

    /**
     * Bloque `infoAdicional`, opcional y SIEMPRE el último elemento del
     * comprobante según la ficha del SRI.
     *
     * @var array<int, CampoAdicionalData>
     */
    public array $infoAdicional = [];

    /** Tope de campos que admite el esquema del SRI. */
    public const int MAXIMO_CAMPOS_ADICIONALES = 15;

    /**
     * Normaliza el wrapper `{infoAdicional: {campoAdicional: X}}` a lista.
     * Cada subtipo llama a este padre antes de lo suyo.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        $properties['infoAdicional'] = Payload::lista(
            data_get($properties, 'infoAdicional.campoAdicional'),
        );

        return $properties;
    }

    /**
     * Añade un campo a `infoAdicional` si no está ya (idempotente: el mismo
     * comprobante puede pasar dos veces por el pipeline).
     *
     * @throws DatoInvalido si el comprobante ya agotó los campos del esquema
     */
    public function agregarCampoAdicional(string $nombre, string $valor): void
    {
        if ($this->tieneCampoAdicional($nombre)) {
            return;
        }

        if (count($this->infoAdicional) >= self::MAXIMO_CAMPOS_ADICIONALES) {
            throw new DatoInvalido(
                "No cabe el campo «{$nombre}»: el comprobante ya usa los "
                .self::MAXIMO_CAMPOS_ADICIONALES
                .' campos adicionales que admite el esquema del SRI.',
            );
        }

        $this->infoAdicional[] = new CampoAdicionalData($nombre, $valor);
    }

    public function tieneCampoAdicional(string $nombre): bool
    {
        foreach ($this->infoAdicional as $campo) {
            if ($campo->nombre === $nombre) {
                return true;
            }
        }

        return false;
    }

    /**
     * El bloque listo para ArrayToXml, o vacío si no hay campos: así un
     * comprobante sin información adicional produce el mismo XML que antes
     * de que existiera este soporte.
     *
     * @return array<string, mixed>
     */
    protected function infoAdicionalXml(): array
    {
        if ($this->infoAdicional === []) {
            return [];
        }

        return [
            'infoAdicional' => [
                'campoAdicional' => array_map(
                    fn (CampoAdicionalData $campo): array => $campo->xmlArray(),
                    $this->infoAdicional,
                ),
            ],
        ];
    }
}
