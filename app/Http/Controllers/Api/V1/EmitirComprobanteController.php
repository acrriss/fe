<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ProcesaEmisiones;
use App\Http\Controllers\Controller;
use App\Http\Requests\EmitirComprobanteRequest;
use App\Sri\Actions\GenerarClaveAcceso;
use App\Sri\Exceptions\ErrorDeApi;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\RegistroDeEmision;
use Illuminate\Http\JsonResponse;

/**
 * Emisión de comprobantes. Ambas modalidades comparten el mismo pipeline:
 *
 *  - síncrona (por defecto): ejecuta la emisión completa y responde con el
 *    resultado (~segundos, depende del SRI).
 *  - asíncrona (?async=1): encola ProcesarComprobanteJob y responde 202
 *    con el id y la clave de acceso, que ya está calculada. El cliente
 *    puede imprimir su RIDE sin esperar al SRI.
 *
 * La clave de acceso la genera el servidor, salvo que el payload traiga
 * una en infoTributaria.claveAcceso: entonces se valida y se respeta.
 */
class EmitirComprobanteController extends Controller
{
    use ProcesaEmisiones;

    public function __invoke(
        EmitirComprobanteRequest $request,
        EmitirComprobante $pipeline,
        RegistroDeEmision $registroDeEmision,
    ): JsonResponse {
        $contribuyente = $this->contribuyenteHabilitado($request);

        // el sublímite solo se distingue cuando ya se agotó algo: la
        // emisión normal no paga un conteo extra
        if ($contribuyente->agotoCuotaMensual()) {
            throw $contribuyente->agotoSublimite()
                ? ErrorDeApi::sublimiteAgotado()
                : ErrorDeApi::cuotaAgotada();
        }

        $comprobante = $request->comprobante();

        // La clave se fija ANTES de encolar: no depende de la red ni del
        // certificado, y el cliente la necesita en el acto para imprimir el
        // RIDE de la venta sin esperar al SRI. Si el integrador la construyó
        // él mismo se respeta, validada contra el comprobante.
        $claveAcceso = GenerarClaveAcceso::para($comprobante, $comprobante->infoTributaria->claveAcceso);

        $registro = $registroDeEmision->crear(
            $comprobante,
            $request->payloadComprobante(),
            $contribuyente,
            $claveAcceso,
            $request->externalId(),
            $request->metadata(),
        );

        return $this->procesarEmision($request, $comprobante, $registro, $contribuyente, $pipeline, $registroDeEmision, $claveAcceso);
    }
}
