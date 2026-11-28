<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al partner de que uno de sus contribuyentes gestionados cruzó un
 * umbral del sublímite mensual que el propio partner le fijó
 * (AvisarConsumoDeCuota). Al 100 % solo ese contribuyente deja de
 * emitir, aunque la cuota pool tenga espacio.
 */
class SublimitePorAgotarse extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'sublimite_por_agotarse';

    public function __construct(
        public string $contribuyente,
        public string $razonSocial,
        public int $umbral,
        public int $emisiones,
        public int $limite,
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
            ->subject($this->titulo())
            ->markdown('mail.sublimite-por-agotarse', [
                'titulo' => $this->titulo(),
                'mensaje' => $this->mensaje(),
                'agotado' => $this->agotado(),
                'url' => route('partner.contribuyentes'),
            ]);
    }

    /**
     * @return array{tipo: string, titulo: string, mensaje: string, url: string, contribuyente: string, umbral: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => self::TIPO,
            'titulo' => $this->titulo(),
            'mensaje' => $this->mensaje(),
            'url' => route('partner.contribuyentes', absolute: false),
            'contribuyente' => $this->contribuyente,
            'umbral' => $this->umbral,
        ];
    }

    private function agotado(): bool
    {
        return $this->umbral >= 100;
    }

    private function titulo(): string
    {
        return $this->agotado()
            ? "{$this->razonSocial} agotó su sublímite mensual"
            : "{$this->razonSocial} usó el {$this->umbral} % de su sublímite mensual";
    }

    private function mensaje(): string
    {
        return $this->agotado()
            ? "Emitió los {$this->limite} comprobantes que le asignaste este mes: no podrá emitir hasta el "
                .now()->addMonthNoOverflow()->startOfMonth()->format('d/m/Y')
            : "Lleva {$this->emisiones} de los {$this->limite} comprobantes que le asignaste este mes";
    }
}
