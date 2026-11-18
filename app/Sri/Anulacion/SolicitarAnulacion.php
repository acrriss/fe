<?php

namespace App\Sri\Anulacion;

use App\Models\Comprobante;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Enums\EventoWebhook;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Enums\TipoIdentificacion;
use App\Sri\Exceptions\AnulacionNoPermitida;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\Support\ComprobanteXmlParser;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * El integrador avisa que anula un comprobante autorizado. La anulación
 * en sí la hace el emisor en SRI en Línea (el SRI no tiene un servicio
 * para anular): aquí se verifica que la normativa la permita, se marca
 * como solicitada y se concilia en el acto. Si el emisor ya la hizo en el
 * portal, la respuesta llega anulada; si no, el job de conciliación la
 * sigue.
 *
 * Es idempotente: pedir de nuevo una anulación en curso no hace nada. Una
 * que quedó sin efecto (el receptor la rechazó) puede pedirse de nuevo
 * mientras siga en plazo.
 */
class SolicitarAnulacion
{
    public function __construct(
        private ConciliarAnulacion $conciliar,
        private ComprobanteXmlParser $parser,
        private RegistroDeEmision $registro,
    ) {}

    /**
     * @throws AnulacionNoPermitida
     */
    public function __invoke(Comprobante $comprobante): Comprobante
    {
        if ($comprobante->anulacion?->enCurso() === true) {
            return $comprobante;
        }

        $this->exigirQueSeaAnulable($comprobante);

        $comprobante->update([
            'anulacion' => EstadoAnulacion::Solicitada,
            'anulado_en' => null,
        ]);

        // la solicitud puede venir del panel: el integrador se entera aquí
        // y no recién con el desenlace
        $this->registro->publicarEvento($comprobante, EventoWebhook::AnulacionSolicitada);

        // si el SRI no responde, la anulación queda solicitada y la
        // conciliación programada vuelve a consultar
        try {
            ($this->conciliar)($comprobante);
        } catch (Throwable $excepcion) {
            report($excepcion);
        }

        return $comprobante;
    }

    /**
     * @throws AnulacionNoPermitida
     */
    private function exigirQueSeaAnulable(Comprobante $comprobante): void
    {
        if ($comprobante->anulacion === EstadoAnulacion::Anulado) {
            throw AnulacionNoPermitida::yaAnulado();
        }

        if ($comprobante->estado !== EstadoComprobante::Autorizado) {
            throw AnulacionNoPermitida::noAutorizado($comprobante->estado);
        }

        if ($this->esFacturaAConsumidorFinal($comprobante)) {
            throw AnulacionNoPermitida::aConsumidorFinal();
        }

        $emitidoEn = $comprobante->emitido_en ?? $comprobante->created_at ?? now();

        if (now()->greaterThan(PlazoAnulacion::limiteParaSolicitar($emitidoEn))) {
            throw AnulacionNoPermitida::fueraDePlazo($comprobante->tipo, PlazoAnulacion::limiteEnLinea($emitidoEn));
        }
    }

    /**
     * El comprador solo consta en el XML. Sin XML no se puede saber, y se
     * deja pasar: el SRI rechazará la anulación en el portal si no procede.
     */
    private function esFacturaAConsumidorFinal(Comprobante $comprobante): bool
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
