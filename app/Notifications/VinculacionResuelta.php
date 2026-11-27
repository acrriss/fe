<?php

namespace App\Notifications;

use App\Models\Vinculacion;
use App\Sri\Enums\EstadoVinculacion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al partner de que el dueño de la cuenta resolvió su solicitud de
 * vinculación (§11, 7d): campana de su panel y correo (si el partner
 * tiene correo de panel; si no, solo la campana).
 */
class VinculacionResuelta extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'vinculacion_resuelta';

    public function __construct(
        public Vinculacion $vinculacion,
        public string $razonSocial,
        public string $ruc,
    ) {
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
            ->subject($this->aprobada()
                ? "{$this->razonSocial} aprobó tu solicitud de vinculación"
                : "{$this->razonSocial} rechazó tu solicitud de vinculación")
            ->markdown('mail.vinculacion-resuelta', [
                'aprobada' => $this->aprobada(),
                'razonSocial' => $this->razonSocial,
                'ruc' => $this->ruc,
                'url' => route('partner.vinculaciones'),
            ]);
    }

    /**
     * @return array{tipo: string, titulo: string, mensaje: string, url: string, vinculacion: string, estado: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => self::TIPO,
            'titulo' => $this->aprobada() ? 'Vinculación aprobada' : 'Vinculación rechazada',
            'mensaje' => $this->aprobada()
                ? "{$this->razonSocial} (RUC {$this->ruc}) aprobó tu solicitud: ya puedes emitir a su nombre"
                : "{$this->razonSocial} (RUC {$this->ruc}) rechazó tu solicitud de vinculación",
            'url' => route('partner.vinculaciones', absolute: false),
            'vinculacion' => $this->vinculacion->uuid,
            'estado' => $this->vinculacion->estado->value,
        ];
    }

    private function aprobada(): bool
    {
        return $this->vinculacion->estado === EstadoVinculacion::Aprobada;
    }
}
