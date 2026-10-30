<?php

use App\Jobs\ProcesarComprobanteJob;
use App\Models\Comprobante;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;

/*
 * Si un job corre más que el retry_after de su conexión, la cola lo da por
 * muerto y otro worker lo toma mientras el primero sigue: una emisión
 * enviada dos veces al SRI. Invariante: todo job termina (timeout) antes
 * de que la cola lo reentregue.
 */

/**
 * @return array<string, array{0: class-string, 1: int}>
 */
function timeouts_de_jobs(): array
{
    $jobs = [];

    foreach (File::files(app_path('Jobs')) as $archivo) {
        $clase = 'App\\Jobs\\'.$archivo->getFilenameWithoutExtension();

        if (is_subclass_of($clase, ShouldQueue::class)) {
            $jobs[class_basename($clase)] = [$clase, (int) new ReflectionClass($clase)->getDefaultProperties()['timeout']];
        }
    }

    return $jobs;
}

it('el retry_after de la conexión supera el timeout de cada job', function (string $conexion) {
    $retryAfter = config()->integer("queue.connections.{$conexion}.retry_after");

    foreach (timeouts_de_jobs() as [$clase, $timeout]) {
        expect($timeout)->toBeGreaterThan(0, "{$clase} debe declarar su timeout")
            ->and($timeout)->toBeLessThan($retryAfter, "{$clase} ({$timeout} s) supera retry_after de {$conexion} ({$retryAfter} s)");
    }
})->with(['redis', 'database']);

it('el timeout por defecto de Horizon queda por debajo del retry_after de redis', function () {
    expect(config()->integer('horizon.defaults.supervisor-1.timeout'))
        ->toBeLessThan(config()->integer('queue.connections.redis.retry_after'));
});

it('el bloqueo de la emisión dura más que el job más largo', function () {
    $bloqueo = ProcesarComprobanteJob::bloqueo(Comprobante::factory()->make());

    foreach (timeouts_de_jobs() as [$clase, $timeout]) {
        expect($bloqueo->expiresAfter)->toBeGreaterThan($timeout, $clase);
    }
});
