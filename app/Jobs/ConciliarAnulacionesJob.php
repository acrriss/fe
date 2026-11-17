<?php

namespace App\Jobs;

use App\Models\Comprobante;
use App\Sri\Anulacion\ConciliarAnulacion;
use App\Sri\Enums\EstadoAnulacion;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;
use Throwable;

/**
 * Recorre las anulaciones en curso y las concilia con la consulta de
 * validez del SRI (§8). Programado: ver routes/console.php.
 *
 * Solo consulta comprobantes cuya anulación se avisó a fe: barrer todos
 * los autorizados dentro del plazo costaría millones de llamadas al mes.
 * Un error al consultar un comprobante (SRI caído, timeout) se reporta y
 * no detiene a los demás; ese comprobante se reintenta en la siguiente
 * ejecución.
 */
#[UniqueFor(900)]
class ConciliarAnulacionesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function handle(ConciliarAnulacion $conciliar): void
    {
        Comprobante::query()
            ->with('contribuyente')
            ->whereIn('anulacion', [EstadoAnulacion::Solicitada, EstadoAnulacion::PendienteDeAnular])
            ->whereNotNull('clave_acceso')
            ->chunkById(100, function ($comprobantes) use ($conciliar): void {
                foreach ($comprobantes as $comprobante) {
                    try {
                        $conciliar($comprobante);
                    } catch (Throwable $excepcion) {
                        report($excepcion);
                    }
                }
            });
    }
}
