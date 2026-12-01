<?php

use App\Jobs\ConsultarValidezJob;
use App\Jobs\EnviarWebhookJob;
use App\Jobs\ProcesarComprobanteJob;
use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Models\WebhookEntrega;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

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

it('el timeout de cada supervisor de Horizon queda por debajo del retry_after de redis', function () {
    foreach (config()->array('horizon.defaults') as $nombre => $supervisor) {
        expect($supervisor['timeout'])->toBeLessThan(config()->integer('queue.connections.redis.retry_after'), $nombre);
    }
});

it('cada cola tiene su propio supervisor de Horizon', function () {
    $atendidas = collect(config()->array('horizon.defaults'))->pluck('queue')->flatten();

    foreach ([...array_values(config()->array('sri.colas')), 'default'] as $cola) {
        expect($atendidas->filter(fn (string $atendida): bool => $atendida === $cola))->toHaveCount(1, $cola);
    }

    foreach (array_keys(config()->array('horizon.environments.production')) as $supervisor) {
        expect(config()->array('horizon.defaults'))->toHaveKey($supervisor);
    }
});

it('cada flujo se encola en su cola', function (Closure $despachar, string $cola, string $job) {
    Queue::fake();

    $despachar();

    Queue::assertPushedOn($cola, $job);
})->with([
    'emisión' => [fn () => ProcesarComprobanteJob::dispatch(Comprobante::factory()->create()), 'emision', ProcesarComprobanteJob::class],
    'reconsulta' => [fn () => ReconsultarAutorizacionJob::programar(Comprobante::factory()->recibido()->create()), 'autorizacion', ReconsultarAutorizacionJob::class],
    'consulta de validez' => [fn () => ConsultarValidezJob::dispatch(Comprobante::factory()->conAnulacion()->create()), 'autorizacion', ConsultarValidezJob::class],
    'webhooks' => [fn () => EnviarWebhookJob::dispatch(WebhookEntrega::factory()->create()), 'webhooks', EnviarWebhookJob::class],
]);

it('el bloqueo de la emisión dura más que el job más largo', function () {
    $bloqueo = ProcesarComprobanteJob::bloqueo(Comprobante::factory()->make());

    foreach (timeouts_de_jobs() as [$clase, $timeout]) {
        expect($bloqueo->expiresAfter)->toBeGreaterThan($timeout, $clase);
    }
});
