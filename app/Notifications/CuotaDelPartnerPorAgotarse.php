<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al partner de que el consumo de su cuota pool cruzó un umbral
 * (AvisarConsumoDeCuota). Al 100 % ninguno de sus contribuyentes
 * gestionados puede emitir hasta el mes siguiente.
 */
class CuotaDelPartnerPorAgotarse extends Notification implements ShouldQueue
{
    use Queueable;

    public const TIPO = 'cuota_del_partner_por_agotarse';

    public function __construct(
        public int $umbral,
        public int $emisiones,
        public int $cuota,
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
            ->markdown('mail.cuota-del-partner-por-agotarse', [
                'titulo' => $this->titulo(),
                'mensaje' => $this->mensaje(),
                'agotada' => $this->agotada(),
                'url' => route('partner.inicio'),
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
            'url' => route('partner.inicio', absolute: false),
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
        return $this->agotada()
            ? "Tus contribuyentes usaron los {$this->cuota} comprobantes de este mes: ninguno podrá emitir hasta el "
                .now()->addMonthNoOverflow()->startOfMonth()->format('d/m/Y')
            : "Tus contribuyentes llevan {$this->emisiones} de {$this->cuota} comprobantes este mes";
    }
}
