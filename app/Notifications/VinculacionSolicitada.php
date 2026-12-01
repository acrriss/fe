<?php

namespace App\Notifications;

use App\Models\Vinculacion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al dueño de una cuenta directa de que un partner pide gestionar
 * su RUC (§11, 7d). Va por correo, porque aprobarla da a un tercero
 * permiso para emitir a su nombre y debe enterarse aunque no entre al
 * panel, y a la campana del panel, que la marca leída al resolverse.
 */
class VinculacionSolicitada extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'vinculacion_solicitada';

    public function __construct(
        public Vinculacion $vinculacion,
        public string $partner,
        public string $razonSocial,
    ) {
        // la vinculación recién creada debe existir cuando corra el worker
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->partner} solicita emitir comprobantes a tu nombre")
            ->markdown('mail.vinculacion-solicitada', [
                'partner' => $this->partner,
                'razonSocial' => $this->razonSocial,
                'url' => route('panel.configuracion'),
            ]);
    }

    /**
     * Forma común a toda notificación del panel: la campana y el listado
     * solo leen `tipo`, `titulo`, `mensaje` y `url`.
     *
     * Requiere acción: sigue sin leer hasta que se apruebe o rechace la
     * solicitud (ResolverVinculacion la marca leída).
     *
     * @return array{tipo: string, titulo: string, mensaje: string, url: string, vinculacion: string, requiere_accion: true}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => self::TIPO,
            'titulo' => 'Solicitud de vinculación',
            'mensaje' => "{$this->partner} solicita emitir comprobantes a nombre de {$this->razonSocial}",
            'url' => route('panel.configuracion', absolute: false),
            'vinculacion' => $this->vinculacion->uuid,
            'requiere_accion' => true,
        ];
    }
}
