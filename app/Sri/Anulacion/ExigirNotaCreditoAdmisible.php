<?php

namespace App\Sri\Anulacion;

use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Sri\Data\NotaCredito\NotaCreditoData;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Enums\TipoIdentificacion;
use App\Sri\Exceptions\NotaCreditoNoAdmitida;
use App\Sri\ValueObjects\ClaveAcceso;
use App\Sri\ValueObjects\Secuencial;

/**
 * Reglas de la nota de crédito que el SRI no valida, o que valida tarde:
 *
 *  - El comprador no puede ser consumidor final. El SRI la rechaza al
 *    autorizar (error 69); aquí se rechaza antes de firmar.
 *  - La factura que modifica no puede ser a consumidor final (Art. 3). El
 *    SRI no lo valida: en pruebas autoriza esa nota si el comprador viene
 *    identificado. fe solo lo sabe de las facturas que emitió.
 */
final class ExigirNotaCreditoAdmisible
{
    public function __construct(private FacturaAConsumidorFinal $facturaAConsumidorFinal) {}

    /**
     * @throws NotaCreditoNoAdmitida
     */
    public function __invoke(NotaCreditoData $nota, Contribuyente $contribuyente): void
    {
        $info = $nota->infoNotaCredito;

        if ($info->tipoIdentificacionComprador === TipoIdentificacion::ConsumidorFinal) {
            throw NotaCreditoNoAdmitida::aConsumidorFinal();
        }

        $factura = $this->facturaModificada($nota, $contribuyente);

        if ($factura !== null && $this->facturaAConsumidorFinal->es($factura)) {
            throw NotaCreditoNoAdmitida::sobreFacturaAConsumidorFinal($info->numDocModificado);
        }
    }

    /**
     * La factura autorizada que emitió fe con el número y la fecha que
     * cita la nota. Esos datos fijan los 39 primeros dígitos de su clave de
     * acceso (§5.2), así que la búsqueda usa el índice único de la clave.
     */
    private function facturaModificada(NotaCreditoData $nota, Contribuyente $contribuyente): ?Comprobante
    {
        $info = $nota->infoNotaCredito;

        if ($info->codDocModificado !== TipoComprobante::Factura
            || preg_match('/^(\d{3})-(\d{3})-(\d{9})$/', $info->numDocModificado, $partes) !== 1) {
            return null;
        }

        $prefijo = ClaveAcceso::prefijo(
            fechaEmision: $info->fechaEmisionDocSustento,
            tipoComprobante: TipoComprobante::Factura,
            ruc: $nota->infoTributaria->ruc,
            ambiente: $nota->infoTributaria->ambiente,
            establecimiento: $partes[1],
            puntoEmision: $partes[2],
            secuencial: Secuencial::fromString($partes[3]),
        );

        return $contribuyente->comprobantes()
            ->where('clave_acceso', 'like', $prefijo.'%')
            ->where('estado', EstadoComprobante::Autorizado)
            ->first();
    }
}
