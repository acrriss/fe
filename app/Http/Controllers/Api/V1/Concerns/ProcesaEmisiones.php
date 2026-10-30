<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Http\Middleware\ManejarIdempotencia;
use App\Http\Requests\EmitirComprobanteRequest;
use App\Http\Resources\ComprobanteResource;
use App\Jobs\ProcesarComprobanteJob;
use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Sri\Data\ComprobanteData;
use App\Sri\Exceptions\EmisionFallida;
use App\Sri\Pipeline\EmisionEnCurso;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\BloqueoDeEmision;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\ValueObjects\ClaveAcceso;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;

/**
 * Ejecución compartida de una emisión (síncrona o asíncrona) y su
 * traducción a respuesta HTTP. La emisión inicial y el reintento solo
 * difieren en cómo obtienen el registro y en la clave a reutilizar.
 */
trait ProcesaEmisiones
{
    protected function procesarEmision(
        EmitirComprobanteRequest $request,
        ComprobanteData $comprobante,
        Comprobante $registro,
        Contribuyente $contribuyente,
        EmitirComprobante $pipeline,
        RegistroDeEmision $registroDeEmision,
        ?ClaveAcceso $claveAcceso = null,
    ): JsonResponse {
        // antes de hablar con el SRI: si esta petición se interrumpe, un
        // reintento con la misma Idempotency-Key retoma ESTE registro
        ManejarIdempotencia::vincular($request, $registro);

        if ($request->boolean('async')) {
            // El job lee del registro el payload (cifrado) y LA MISMA clave
            // que ya se respondió al cliente; la valida contra el payload.
            ProcesarComprobanteJob::dispatch($registro);

            return (new ComprobanteResource($registro))
                ->response()
                ->setStatusCode(202);
        }

        $emision = new EmisionEnCurso(
            comprobante: $comprobante,
            certificado: $contribuyente->certificadoFirma(),
            leyendas: $contribuyente->leyendasEmisor(),
        );
        $emision->claveAcceso = $claveAcceso;

        try {
            // el resultado se persiste con el candado tomado: un job que
            // retome el registro no puede colarse entre el SRI y la BD
            $fallo = BloqueoDeEmision::durante($registro, function () use ($registroDeEmision, $registro, $pipeline, $emision): ?EmisionFallida {
                try {
                    $registroDeEmision->completar($registro, $pipeline->emitir($emision));

                    return null;
                } catch (EmisionFallida $fallo) {
                    $registroDeEmision->fallar($registro, $fallo, $emision);

                    return $fallo;
                }
            });
        } catch (LockTimeoutException) {
            abort(409, 'El comprobante tiene una emisión en curso; consulte su estado en unos segundos.');
        }

        if ($fallo !== null) {
            return response()->json([
                'emitido' => false,
                'id' => $registro->uuid,
                'etapa' => $fallo->etapa,
                'error' => $fallo->getMessage(),
                'mensajes' => array_map(strval(...), $fallo->mensajes),
                'claveAcceso' => $emision->claveAcceso?->value,
            ], 422);
        }

        return response()->json([
            'emitido' => true,
            'id' => $registro->uuid,
            'tipo' => $request->tipoComprobante()->rootElement(),
            'claveAcceso' => $emision->claveAcceso()->value,
            'autorizacion' => [
                'estado' => $emision->autorizacion?->estado,
                'numero' => $emision->autorizacion?->numeroAutorizacion,
                'fecha' => $emision->autorizacion?->fechaAutorizacion?->toIso8601String(),
                'mensajes' => array_map(strval(...), $emision->autorizacion->mensajes ?? []),
            ],
            'xmlFirmado' => base64_encode($emision->xmlFirmado()),
        ]);
    }

    protected function contribuyenteHabilitado(EmitirComprobanteRequest $request): Contribuyente
    {
        $contribuyente = $request->contribuyente()
            ?? abort(403, 'El usuario no pertenece a ningún contribuyente.');

        abort_unless(
            $contribuyente->tieneCertificado(),
            409,
            'El contribuyente no tiene un certificado de firma configurado.',
        );

        return $contribuyente;
    }
}
