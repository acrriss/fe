<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al contribuyente directo de que su consumo del mes cruzó un umbral
 * de la cuota de su plan (AvisarConsumoDeCuota). Al 100 % ya no puede
 * emitir hasta el mes siguiente.
 */
class CuotaPorAgotarse extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'cuota_por_agotarse';

    public function __construct(
        public int $umbral,
        public int $emisiones,
        public int $cuota,
        public ?string $plan,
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
            ->markdown('mail.cuota-por-agotarse', [
                'titulo' => $this->titulo(),
                'mensaje' => $this->mensaje(),
                'agotada' => $this->agotada(),
                'url' => route('panel.inicio'),
            ]);
    }

    /**
     * @return array{tipo: string, titulo: string, mensaje: string, url: string, umbral: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => self::TIPO,
            'titulo' => $this->titulo(),
            'mensaje' => $this->mensaje(),
            'url' => route('panel.inicio', absolute: false),
            'umbral' => $this->umbral,
        ];
    }

    private function agotada(): bool
    {
        return $this->umbral >= 100;
    }

    private function titulo(): string
    {
        return $this->agotada()
            ? 'Cuota mensual agotada'
            : "Usaste el {$this->umbral} % de tu cuota mensual";
    }

    private function mensaje(): string
    {
        $plan = $this->plan !== null ? " del plan {$this->plan}" : '';

        return $this->agotada()
            ? "Usaste los {$this->cuota} comprobantes{$plan} de este mes: no podrás emitir hasta el "
                .now()->addMonthNoOverflow()->startOfMonth()->format('d/m/Y')
            : "Llevas {$this->emisiones} de {$this->cuota} comprobantes{$plan} este mes";
    }
}
