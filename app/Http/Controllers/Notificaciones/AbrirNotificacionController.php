<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Concerns\ResuelveDestinatario;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Abrir una notificación desde la campana o el listado: la marca leída y
 * lleva a su destino. Una notificación ajena responde 404.
 */
class AbrirNotificacionController extends Controller
{
    use ResuelveDestinatario;

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $notificacion = $this->destinatario($request)->notifications()->whereKey($id)->first() ?? abort(404);

        $notificacion->markAsRead();

        return redirect($notificacion->url() ?? $this->rutaDelPanel($request, 'notificaciones'));
    }
}
