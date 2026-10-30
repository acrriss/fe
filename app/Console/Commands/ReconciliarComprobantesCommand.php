<?php

namespace App\Console\Commands;

use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Registro\RegistroDeEmision;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reconciliador: la base de datos es la fuente de verdad y la cola solo
 * transporte. Si un job se perdió (worker muerto, Redis reiniciado), este
 * comando lo recupera desde el registro:
 *
 *  - PENDIENTES que no avanzan: se retoma la emisión con el payload cifrado
 *    que conserva el registro y su misma clave de acceso (§5.10).
 *  - RECIBIDOS dentro de la ventana de 24 h (§5.12): se reencola la
 *    reconsulta de su autorización.
 *
 * Ambos jobs son únicos por comprobante: mientras el original siga vivo,
 * el reencolado no lo duplica.
 */
class ReconciliarComprobantesCommand extends Command
{
    protected $signature = 'comprobantes:reconciliar';

    protected $description = 'Retoma las emisiones pendientes y las reconsultas de comprobantes recibidos que se hayan perdido en la cola';

    public function handle(RegistroDeEmision $registroDeEmision): int
    {
        $pendientes = $this->reencolar(
            Comprobante::query()
                ->where('estado', EstadoComprobante::Pendiente)
                ->whereNotNull('payload')
                ->where('updated_at', '<', now()->subMinutes(config()->integer('sri.reconciliacion.pendientes_tras_minutos'))),
            fn (Comprobante $registro) => $registroDeEmision->retomar($registro),
        );

        $recibidos = $this->reencolar(
            Comprobante::query()
                ->where('estado', EstadoComprobante::Recibido)
                ->whereBetween('updated_at', [
                    now()->subHours(ReconsultarAutorizacionJob::ventanaHoras()),
                    now()->subMinutes(config()->integer('sri.reconciliacion.recibidos_tras_minutos')),
                ]),
            fn (Comprobante $registro) => ReconsultarAutorizacionJob::dispatch($registro),
        );

        $this->info("Revisados: {$pendientes} pendientes y {$recibidos} recibidos (los que ya tienen un job en curso no se duplican).");

        return self::SUCCESS;
    }

    /**
     * @param  Builder<Comprobante>  $consulta
     * @param  callable(Comprobante): mixed  $despachar
     */
    private function reencolar(Builder $consulta, callable $despachar): int
    {
        $revisados = 0;

        $consulta->chunkById(500, function (Collection $registros) use ($despachar, &$revisados): void {
            foreach ($registros as $registro) {
                $despachar($registro);
                $revisados++;
            }
        });

        return $revisados;
    }
}
