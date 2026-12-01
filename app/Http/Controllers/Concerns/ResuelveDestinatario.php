<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Partner;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Las notificaciones son las mismas en los dos paneles: las rutas
 * `partner.*` atienden al partner (guard partner-web) y el resto al
 * usuario del contribuyente (guard web). Cada panel solo ve las suyas,
 * aunque el navegador tenga abiertas ambas sesiones.
 */
trait ResuelveDestinatario
{
    private function esPanelDePartner(Request $request): bool
    {
        return $request->routeIs('partner.*');
    }

    private function destinatario(Request $request): User|Partner
    {
        $destinatario = $this->esPanelDePartner($request)
            ? $request->user('partner-web')
            : $request->user('web');

        if (! $destinatario instanceof User && ! $destinatario instanceof Partner) {
            abort(403);
        }

        return $destinatario;
    }

    /**
     * Ruta con nombre del panel actual (p. ej. `notificaciones`).
     */
    private function rutaDelPanel(Request $request, string $nombre): string
    {
        return route(($this->esPanelDePartner($request) ? 'partner.' : 'panel.').$nombre);
    }
}
