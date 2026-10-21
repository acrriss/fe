<?php

namespace App\Sri\Data;

use App\Sri\Catalogos\FormasPago;
use App\Sri\Data\Concerns\RechazaClavesDesconocidas;
use App\Sri\Exceptions\DatoInvalido;
use App\Sri\Support\Payload;
use Spatie\LaravelData\Data;

/**
 * Forma de pago (<pagos><pago>), común a factura, nota de débito y
 * liquidación de compra. `formaPago` sigue la tabla 24 de la ficha del SRI.
 *
 * `descripcion` no es del SRI: es el nombre con que el emisor conoce el
 * pago («DeUna», «Transferencia»), que el RIDE imprime en vez del nombre
 * normativo. La Tabla 24 agrupa medios muy distintos bajo un mismo código
 * —transferencia, cheque y billeteras comparten el 20— y el comprador no
 * reconoce «Otros con utilización del sistema financiero». No viaja en el
 * XML: el comprobante autorizado es el mismo con o sin ella.
 */
final class PagoData extends Data
{
    use RechazaClavesDesconocidas;

    /** Cabe en el cuadro «Forma de pago» del RIDE sin desbordarlo. */
    public const int MAXIMO_DESCRIPCION = 100;

    /**
     * Normaliza el bloque <pagos> del payload y exige al menos un <pago>: la
     * ficha lo marca *Obligatorio* en factura, nota de débito y liquidación
     * de compra (Anexo 1), y el Anexo 2 lo imprime en sus tres RIDE.
     *
     * @return array<int, mixed>
     */
    public static function listaObligatoria(mixed $pagos, string $comprobante): array
    {
        $lista = Payload::lista(data_get($pagos, 'pago'));

        if ($lista === []) {
            throw DatoInvalido::porFormato(
                'pagos',
                "al menos una forma de pago (<pagos><pago>), que la ficha exige en toda {$comprobante}",
                'vacío',
            );
        }

        return $lista;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        /*
         * La Tabla 24 es una lista cerrada, así que el servicio la valida:
         * un código retirado (02-14) o inventado lo rechaza el SRI al
         * autorizar, y ahí el error llega tarde y sin explicación. Aquí es
         * un 422 que nombra el campo y el valor.
         */
        $formaPago = data_get($properties, 'formaPago');

        if (is_scalar($formaPago) && ! FormasPago::existe((string) $formaPago)) {
            throw DatoInvalido::porFormato(
                'formaPago',
                'un código de la Tabla 24 de la ficha ('.implode(', ', FormasPago::todos()).')',
                (string) $formaPago,
            );
        }

        if (array_key_exists('descripcion', $properties)) {
            $properties['descripcion'] = self::descripcionValida($properties['descripcion']);
        }

        return self::soloClavesConocidas($properties);
    }

    /**
     * La descripción sin los espacios de los extremos.
     *
     * @throws DatoInvalido si no es texto, viene vacía o no cabe
     */
    private static function descripcionValida(mixed $descripcion): ?string
    {
        if ($descripcion === null) {
            return null;
        }

        $esperado = 'un texto de 1 a '.self::MAXIMO_DESCRIPCION.' caracteres';

        if (! is_string($descripcion)) {
            throw DatoInvalido::porFormato('descripcion', $esperado, get_debug_type($descripcion));
        }

        $recortada = trim($descripcion);
        $largo = mb_strlen($recortada);

        if ($largo === 0 || $largo > self::MAXIMO_DESCRIPCION) {
            throw DatoInvalido::porFormato('descripcion', $esperado, $descripcion);
        }

        return $recortada;
    }

    public function __construct(
        public string $formaPago,
        public string $total,
        public ?string $plazo = null,
        public ?string $unidadTiempo = null,
        public ?string $descripcion = null,
    ) {}

    /**
     * Sin `descripcion`, que no es parte del esquema del SRI.
     *
     * @return array<string, string>
     */
    public function xmlArray(): array
    {
        return Payload::sinNulos([
            'formaPago' => $this->formaPago,
            'total' => $this->total,
            'plazo' => $this->plazo,
            'unidadTiempo' => $this->unidadTiempo,
        ]);
    }
}
