<?php

namespace App\Sri\Vinculacion;

use App\Models\Notificacion;
use App\Models\User;
use App\Models\Vinculacion;
use App\Models\WebhookEndpoint;
use App\Notifications\VinculacionResuelta;
use App\Notifications\VinculacionSolicitada;
use App\Sri\Enums\EventoWebhook;

/**
 * El dueño de la cuenta directa aprueba o rechaza la solicitud de un
 * partner (§11, 7d). Al aprobar, el contribuyente pasa a ser gestionado
 * por el partner; en ambos casos:
 *
 *  - el aviso de la solicitud deja de estar pendiente para todos los
 *    usuarios del contribuyente;
 *  - el partner se entera por webhook (vinculacion.aprobada/rechazada, a
 *    sus endpoints) y por notificación (campana de su panel y correo).
 *
 * Quien llama ya verificó que la solicitud está pendiente.
 */
class ResolverVinculacion
{
    public function aprobar(Vinculacion $vinculacion): void
    {
        $vinculacion->aprobar();

        $this->avisar($vinculacion, EventoWebhook::VinculacionAprobada);
    }

    public function rechazar(Vinculacion $vinculacion): void
    {
        $vinculacion->rechazar();

        $this->avisar($vinculacion, EventoWebhook::VinculacionRechazada);
    }

    private function avisar(Vinculacion $vinculacion, EventoWebhook $evento): void
    {
        $this->marcarSolicitudLeida($vinculacion);

        $partner = $vinculacion->partner;
        $contribuyente = $vinculacion->contribuyente;

        if ($partner === null || $contribuyente === null) {
            return;
        }

        WebhookEndpoint::publicarAlPartner(
            $evento,
            $partner,
            [
                // el id solo cuando ya lo gestiona: es el valor de X-Contribuyente
                'id' => $evento === EventoWebhook::VinculacionAprobada ? $contribuyente->uuid : null,
                'ruc' => $contribuyente->ruc,
            ],
            // la misma forma que GET /vinculaciones de la API de partners
            [
                'id' => $vinculacion->uuid,
                'ruc' => $contribuyente->ruc,
                'razonSocial' => $contribuyente->razon_social,
                'estado' => $vinculacion->estado->value,
                ...($evento === EventoWebhook::VinculacionAprobada ? ['contribuyente' => $contribuyente->uuid] : []),
                'solicitadaEn' => $vinculacion->created_at?->toIso8601String(),
                'resueltaEn' => $vinculacion->resuelta_en?->toIso8601String(),
            ],
        );

        $partner->notify(new VinculacionResuelta($vinculacion, $contribuyente->razon_social, $contribuyente->ruc));
    }

    /**
     * Acotar por destinatario usa el índice de `notifiable`; el filtro
     * JSON solo recorre las notificaciones de esos usuarios.
     */
    private function marcarSolicitudLeida(Vinculacion $vinculacion): void
    {
        Notificacion::query()
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', User::query()->where('contribuyente_id', $vinculacion->contribuyente_id)->select('id'))
            ->where('type', VinculacionSolicitada::class)
            ->where('data->vinculacion', $vinculacion->uuid)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
