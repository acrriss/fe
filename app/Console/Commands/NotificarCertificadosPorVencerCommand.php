<?php

namespace App\Console\Commands;

use App\Models\Contribuyente;
use App\Models\WebhookEndpoint;
use App\Notifications\CertificadoPorVencer;
use App\Sri\Enums\EventoWebhook;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Avisa de los certificados que vencen exactamente en alguno de los
 * umbrales configurados (30/7/1 días por defecto): publica el webhook
 * `certificado.por_vencer` (§11) para el integrador y notifica a los
 * usuarios del contribuyente (campana y correo). Programado a diario:
 * cada umbral dispara una sola vez, sin necesidad de registrar avisos
 * previos.
 *
 * El evento dice si fe avisó por correo (`notificadoPorCorreo`): un
 * contribuyente aprovisionado por un partner no tiene usuarios en el
 * panel, así que el integrador sabe cuándo le toca avisar a él y cuándo
 * duplicaría el correo.
 */
class NotificarCertificadosPorVencerCommand extends Command
{
    protected $signature = 'webhooks:certificados-por-vencer';

    protected $description = 'Avisa (webhook certificado.por_vencer y notificación) de los certificados que vencen en los umbrales configurados';

    public function handle(): int
    {
        $notificados = 0;

        foreach (config()->array('sri.webhooks.certificado_umbrales_dias', [30, 7, 1]) as $dias) {
            if (! is_int($dias)) {
                continue;
            }

            $porVencer = Contribuyente::query()
                ->whereDate('certificado_valido_hasta', today()->addDays($dias))
                ->get();

            foreach ($porVencer as $contribuyente) {
                $validoHasta = $contribuyente->certificado_valido_hasta;
                $usuarios = $contribuyente->destinatariosDeNotificaciones();
                $notificadoPorCorreo = $validoHasta !== null && $usuarios->isNotEmpty();

                WebhookEndpoint::publicar(EventoWebhook::CertificadoPorVencer, $contribuyente, [
                    'titular' => $contribuyente->certificado_titular,
                    'validoHasta' => $validoHasta?->toIso8601String(),
                    'diasRestantes' => $dias,
                    'notificadoPorCorreo' => $notificadoPorCorreo,
                ]);

                if ($notificadoPorCorreo) {
                    Notification::send($usuarios, new CertificadoPorVencer($dias, $validoHasta));
                }

                $notificados++;
            }
        }

        $this->info("Certificados por vencer notificados: {$notificados}.");

        return self::SUCCESS;
    }
}
