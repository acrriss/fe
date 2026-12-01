<?php

namespace App\Http\Controllers\Notificaciones;

use App\Http\Controllers\Concerns\ResuelveDestinatario;
use App\Http\Controllers\Controller;
use App\Models\Notificacion;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Listado completo de las notificaciones ("Ver todas" de la campana), de
 * la más reciente a la más antigua, en el panel que corresponda.
 */
class NotificacionesController extends Controller
{
    use ResuelveDestinatario;

    public function __invoke(Request $request): Response
    {
        return Inertia::render($this->esPanelDePartner($request) ? 'PartnerPanel/Notificaciones' : 'Panel/Notificaciones', [
            'notificaciones' => $this->destinatario($request)->notifications()
                ->paginate(20)
                ->through(fn (Notificacion $notificacion): array => $notificacion->paraPanel()),
        ]);
    }
}
