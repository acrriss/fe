<?php

namespace App\Sri\Anulacion;

use App\Models\Comprobante;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Enums\TipoIdentificacion;
use App\Sri\Support\ComprobanteXmlParser;
use Illuminate\Support\Facades\Storage;

/**
 * Una factura a consumidor final no se anula una vez transmitida ni admite
 * nota de crédito (Res. NAC-DGERCGC25-00000014, Art. 3, último inciso).
 *
 * El comprador solo consta en el XML guardado. Sin XML no se puede saber y
 * se responde que no: el SRI decide en el portal.
 */
final class FacturaAConsumidorFinal
{
    public function __construct(private ComprobanteXmlParser $parser) {}

    public function es(Comprobante $comprobante): bool
    {
        if ($comprobante->tipo !== TipoComprobante::Factura || $comprobante->xml_path === null) {
            return false;
        }

        $xml = Storage::get($comprobante->xml_path);

        if ($xml === null) {
            return false;
        }

        $factura = $this->parser->parse($xml);

        return $factura instanceof FacturaData
            && $factura->infoFactura->tipoIdentificacionComprador === TipoIdentificacion::ConsumidorFinal;
    }
}
