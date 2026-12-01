<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Concerns\ResuelveDestinatario;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Marcar todas como leídas" de la campana y del listado. No toca las que
 * requieren acción: esas se marcan al resolver lo que piden.
 */
class MarcarNotificacionesLeidasController extends Controller
{
    use ResuelveDestinatario;

    public function __invoke(Request $request): RedirectResponse
    {
        $this->destinatario($request)->unreadNotifications()->informativas()->update(['read_at' => now()]);

        return back();
    }
}
