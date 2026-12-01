<?php

namespace App\Jobs;

use App\Models\Comprobante;
use App\Sri\Enums\EstadoAnulacion;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;

/**
 * Recorre las anulaciones en curso y encola la conciliación de cada una
 * con la consulta de validez del SRI (§8, ConsultarValidezJob).
 * Programado: ver routes/console.php.
 *
 * Solo consulta comprobantes cuya anulación se avisó a fe: barrer todos
 * los autorizados dentro del plazo costaría millones de llamadas al mes.
 * Este job no habla con el SRI: solo reparte, así que termina en segundos
 * aunque haya miles de anulaciones en curso o el SRI esté lento.
 */
#[UniqueFor(900)]
class ConciliarAnulacionesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(): void
    {
        Comprobante::query()
            ->whereIn('anulacion', [EstadoAnulacion::Solicitada, EstadoAnulacion::PendienteDeAnular])
            ->whereNotNull('clave_acceso')
            ->chunkById(500, function ($comprobantes): void {
                foreach ($comprobantes as $comprobante) {
                    ConsultarValidezJob::dispatch($comprobante);
                }
            });
    }
}
