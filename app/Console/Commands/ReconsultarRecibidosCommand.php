<?php

namespace App\Console\Commands;

use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Sri\Enums\EstadoComprobante;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reconciliador de la reconsulta (§5.12): reencola los comprobantes que
 * siguen RECIBIDOS dentro de la ventana de 24 h. La base de datos es la
 * fuente de verdad y la cola solo transporte: si una reconsulta se perdió
 * (worker muerto, Redis reiniciado), este comando la recupera. Mientras la
 * reconsulta original siga viva, el reencolado no la duplica (el job es
 * único por comprobante).
 */
class ReconsultarRecibidosCommand extends Command
{
    protected $signature = 'comprobantes:reconsultar-recibidos';

    protected $description = 'Reencola la reconsulta de autorización de los comprobantes que siguen RECIBIDOS';

    public function handle(): int
    {
        $revisados = 0;

        Comprobante::query()
            ->where('estado', EstadoComprobante::Recibido)
            ->whereBetween('updated_at', [
                now()->subHours(ReconsultarAutorizacionJob::ventanaHoras()),
                now()->subMinutes(config()->integer('sri.autorizacion.reconsulta.reconciliar_tras_minutos')),
            ])
            ->chunkById(500, function (Collection $recibidos) use (&$revisados): void {
                foreach ($recibidos as $registro) {
                    ReconsultarAutorizacionJob::dispatch($registro);
                    $revisados++;
                }
            });

        $this->info("Comprobantes recibidos revisados para reconsulta: {$revisados} (los que ya tienen una en curso no se duplican).");

        return self::SUCCESS;
    }
}
