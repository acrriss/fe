<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Notificacion;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Listado completo de las notificaciones del usuario ("Ver todas" de la
 * campana), de la más reciente a la más antigua.
 */
class NotificacionesController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Panel/Notificaciones', [
            'notificaciones' => $user->notifications()
                ->paginate(20)
                ->through(fn (Notificacion $notificacion): array => $notificacion->paraPanel()),
        ]);
    }
}
