<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Concerns\ResuelveDestinatario;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consulta periódica de la campana. Endpoint JSON propio en lugar de un
 * partial reload de Inertia: así no se vuelve a ejecutar el controller de
 * la página en la que está el usuario en cada consulta.
 */
class CampanaController extends Controller
{
    use ResuelveDestinatario;

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json($this->destinatario($request)->campana());
    }
}
