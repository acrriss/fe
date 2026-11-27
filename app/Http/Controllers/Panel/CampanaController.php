<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consulta periódica de la campana del panel. Endpoint JSON propio en
 * lugar de un partial reload de Inertia: así no se vuelve a ejecutar el
 * controller de la página en la que está el usuario en cada consulta.
 */
class CampanaController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($user->campana());
    }
}
