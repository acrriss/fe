<?php

namespace App\Jobs;

use App\Models\Comprobante;
use App\Sri\Anulacion\ConciliarAnulacion;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;
use Throwable;

/**
 * Concilia la anulación en curso de UN comprobante con la consulta de
 * validez del SRI (§8). Lo encola ConciliarAnulacionesJob, uno por
 * comprobante: así cada llamada al SRI tiene su propio timeout y un
 * volumen grande de anulaciones se reparte entre los workers.
 *
 * Va en la cola de autorización (la de las consultas al SRI) y es único
 * por comprobante durante el intervalo de la conciliación: si el SRI está
 * lento, la siguiente pasada no lo encola dos veces. Un fallo técnico se
 * reporta y la siguiente pasada lo vuelve a intentar.
 */
#[UniqueFor(900)]
class ConsultarValidezJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Una sola llamada SOAP (sri.soap: 10 s de conexión + 30 de respuesta). */
    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Comprobante $comprobante)
    {
        $this->onQueue(config()->string('sri.colas.autorizacion'));
    }

    public function uniqueId(): string
    {
        return $this->comprobante->uuid;
    }

    public function handle(ConciliarAnulacion $conciliar): void
    {
        try {
            $conciliar($this->comprobante->refresh());
        } catch (Throwable $excepcion) {
            report($excepcion);
        }
    }
}
