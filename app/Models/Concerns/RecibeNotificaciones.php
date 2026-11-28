<?php

namespace App\Models\Concerns;

use App\Models\Notificacion;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notifiable;

/**
 * Destinatario de notificaciones de un panel (usuario del contribuyente o
 * partner): usa el modelo propio Notificacion (podable y con su
 * representación para la campana) en lugar de DatabaseNotification.
 */
trait RecibeNotificaciones
{
    use Notifiable;

    /**
     * @return MorphMany<Notificacion, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notificacion::class, 'notifiable')->latest();
    }

    /**
     * @return MorphMany<Notificacion, $this>
     */
    public function unreadNotifications(): MorphMany
    {
        return $this->notifications()->unread();
    }

    /**
     * Lo que muestra la campana del panel: el contador de no leídas (las
     * que requieren acción cuentan hasta resolverse), cuántas de ellas
     * requieren acción y las cinco más recientes. Lo comparten el prop
     * `campana` y su consulta periódica.
     *
     * @return array{no_leidas: int, requieren_accion: int, recientes: list<array{id: string, titulo: string, mensaje: string, url: string|null, leida: bool, requiere_accion: bool, creada_en: string|null}>}
     */
    public function campana(): array
    {
        return [
            'no_leidas' => $this->unreadNotifications()->count(),
            'requieren_accion' => $this->unreadNotifications()->requierenAccion()->count(),
            'recientes' => array_values($this->notifications()
                ->limit(5)
                ->get()
                ->map(fn (Notificacion $notificacion): array => $notificacion->paraPanel())
                ->all()),
        ];
    }
}
