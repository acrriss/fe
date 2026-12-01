<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Concerns\ResuelveDestinatario;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Abrir una notificación desde la campana o el listado: lleva a su
 * destino y la marca leída, salvo que requiera acción (se marca al
 * resolverse). Una notificación ajena responde 404.
 */
class AbrirNotificacionController extends Controller
{
    use ResuelveDestinatario;

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        $notificacion = $this->destinatario($request)->notifications()->whereKey($id)->first() ?? abort(404);

        // un aviso que pide una decisión sigue sin leer hasta resolverla
        if (! $notificacion->requiereAccion()) {
            $notificacion->markAsRead();
        }

        return redirect($notificacion->url() ?? $this->rutaDelPanel($request, 'notificaciones'));
    }
}
