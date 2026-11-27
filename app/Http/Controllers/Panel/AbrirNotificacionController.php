<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Abrir una notificación desde la campana o el listado: la marca leída y
 * lleva a su destino. Una notificación de otro usuario responde 404.
 */
class AbrirNotificacionController extends Controller
{
    public function __invoke(Request $request, string $id): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $notificacion = $user->notifications()->whereKey($id)->first() ?? abort(404);

        $notificacion->markAsRead();

        return redirect($notificacion->url() ?? route('panel.notificaciones'));
    }
}
