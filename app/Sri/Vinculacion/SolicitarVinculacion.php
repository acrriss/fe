<?php

namespace App\Sri\Vinculacion;

use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\Vinculacion;
use App\Notifications\VinculacionSolicitada;
use App\Sri\Enums\EstadoVinculacion;
use Illuminate\Support\Facades\Notification;

/**
 * Un partner pide gestionar un RUC que ya existe como cuenta directa
 * (§11, 7d). Único camino de creación, lo comparten la API y el panel del
 * partner: quien llama ya verificó que el contribuyente no es gestionado.
 *
 * Es idempotente, también ante solicitudes simultáneas: si ya hay una
 * pendiente de ese partner se devuelve la misma (`wasRecentlyCreated` en
 * false) y no se vuelve a notificar al dueño.
 */
class SolicitarVinculacion
{
    public function __invoke(Partner $partner, Contribuyente $contribuyente): Vinculacion
    {
        // el índice único (partner, contribuyente, pendiente) resuelve la
        // carrera: si otra petición la creó entre la búsqueda y el insert,
        // firstOrCreate atrapa la violación y devuelve esa misma fila
        $vinculacion = $partner->vinculaciones()->firstOrCreate([
            'contribuyente_id' => $contribuyente->id,
            'estado' => EstadoVinculacion::Pendiente,
        ]);

        if (! $vinculacion->wasRecentlyCreated) {
            return $vinculacion;
        }

        Notification::send(
            $contribuyente->destinatariosDeNotificaciones(),
            new VinculacionSolicitada($vinculacion, $partner->nombre, $contribuyente->razon_social),
        );

        return $vinculacion;
    }
}
