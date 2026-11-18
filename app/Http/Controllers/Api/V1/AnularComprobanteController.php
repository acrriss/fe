<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolverContribuyente;
use App\Http\Resources\ComprobanteResource;
use App\Models\Comprobante;
use App\Sri\Anulacion\SolicitarAnulacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aviso de anulación de un comprobante autorizado. El SRI no tiene un
 * servicio para anular: el emisor anula en SRI en Línea y fe concilia el
 * resultado. Responde 200 si el SRI ya lo reporta anulado y 202 si la
 * anulación sigue en curso (el desenlace llega por webhook).
 */
class AnularComprobanteController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, SolicitarAnulacion $solicitar): JsonResponse
    {
        // aislamiento entre contribuyentes: un id ajeno "no existe"
        abort_unless(
            $comprobante->contribuyente_id === ResolverContribuyente::de($request)?->id,
            404,
        );

        $comprobante = $solicitar($comprobante);

        return new ComprobanteResource($comprobante)
            ->response()
            ->setStatusCode($comprobante->anulacion?->enCurso() === true ? 202 : 200);
    }
}
