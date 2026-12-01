<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Aviso a los usuarios del contribuyente de que su certificado de firma
 * vence pronto (§11, mismos umbrales que el webhook certificado.por_vencer).
 * Un contribuyente directo no tiene integrador que escuche el webhook: sin
 * este aviso se enteraría recién cuando el SRI rechace la firma.
 */
class CertificadoPorVencer extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'certificado_por_vencer';

    public function __construct(
        public int $diasRestantes,
        public Carbon $validoHasta,
    ) {}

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
            ->subject("Tu certificado de firma {$this->cuando()}")
            ->markdown('mail.certificado-por-vencer', [
                'cuando' => $this->cuando(),
                'validoHasta' => $this->validoHasta->format('d/m/Y'),
                'url' => route('panel.configuracion'),
            ]);
    }

    /**
     * @return array{tipo: string, titulo: string, mensaje: string, url: string, dias_restantes: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => self::TIPO,
            'titulo' => 'Certificado de firma por vencer',
            'mensaje' => "Tu certificado de firma {$this->cuando()} ({$this->validoHasta->format('d/m/Y')}). "
                .'Cárgalo renovado en Configuración para seguir emitiendo',
            'url' => route('panel.configuracion', absolute: false),
            'dias_restantes' => $this->diasRestantes,
        ];
    }

    private function cuando(): string
    {
        return $this->diasRestantes === 1
            ? 'vence mañana'
            : "vence en {$this->diasRestantes} días";
    }
}
