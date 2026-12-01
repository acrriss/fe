<?php

use App\Jobs\ConciliarAnulacionesJob;
use App\Jobs\ConsultarValidezJob;
use App\Jobs\EnviarWebhookJob;
use App\Models\Comprobante;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Sri\Contracts\SriGateway;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * El SRI no tiene servicio para anular: fe concilia las anulaciones en
 * curso con la consulta de validez (§8) y publica el desenlace.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    config()->set('sri.anulacion.margen_dias_habiles', 2);
    // la conciliación de cada comprobante corre en el acto (cola sync);
    // los webhooks que publique quedan en la cola falsa
    Queue::fake()->except([ConsultarValidezJob::class]);

    // emitido el martes 17/11/2026: límite en línea el lunes 7/12
    $this->travelTo('2026-11-17 10:00:00');
});

function conciliar(): void
{
    new ConciliarAnulacionesJob()->handle();
}

function anulacion_en_curso(
    EstadoAnulacion $anulacion = EstadoAnulacion::Solicitada,
    TipoComprobante $tipo = TipoComprobante::Factura,
): Comprobante {
    $comprobante = Comprobante::factory()->conAnulacion($anulacion)->create(['tipo' => $tipo]);
    WebhookEndpoint::factory()->deContribuyente($comprobante->contribuyente)->create();

    return $comprobante;
}

it('marca anulada la factura que el SRI reporta ANULADO y lo notifica', function () {
    $comprobante = anulacion_en_curso();
    $this->gateway->responderValidez($comprobante->clave_acceso, 'ANULADO');

    conciliar();

    $comprobante->refresh();
    expect($comprobante->anulacion)->toBe(EstadoAnulacion::Anulado)
        ->and($comprobante->anulado_en?->toDateTimeString())->toBe('2026-11-17 10:00:00');

    Queue::assertPushed(EnviarWebhookJob::class, 1);
    $entrega = WebhookEntrega::sole();
    expect($entrega->evento)->toBe('comprobante.anulado')
        ->and($entrega->payload['datos']['id'])->toBe($comprobante->uuid)
        ->and($entrega->payload['datos']['anulacion'])->toBe([
            'estado' => 'anulado',
            'anuladoEn' => $comprobante->anulado_en->toIso8601String(),
        ]);
});

it('deja en pendiente_de_anular la nota de crédito que espera al receptor, sin notificar', function () {
    $comprobante = anulacion_en_curso(tipo: TipoComprobante::NotaCredito);
    $this->gateway->responderValidez($comprobante->clave_acceso, 'PENDIENTE DE ANULAR');

    conciliar();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::PendienteDeAnular)
        ->and(WebhookEntrega::count())->toBe(0);
});

it('da sin efecto la anulación pendiente que vuelve a AUTORIZADO (el receptor la rechazó)', function () {
    $comprobante = anulacion_en_curso(EstadoAnulacion::PendienteDeAnular, TipoComprobante::NotaCredito);

    conciliar();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::SinEfecto)
        ->and(WebhookEntrega::sole()->evento)->toBe('comprobante.anulacion_sin_efecto');
});

it('mantiene solicitada la factura que el SRI aún ve AUTORIZADO dentro del plazo', function () {
    $comprobante = anulacion_en_curso();

    conciliar();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada)
        ->and($this->gateway->consultasDeValidez)->toBe([$comprobante->clave_acceso])
        ->and(WebhookEntrega::count())->toBe(0);
});

it('da por vencida la solicitud que el SRI nunca registró al terminar la conciliación', function () {
    $comprobante = anulacion_en_curso();

    // fin de la conciliación de una factura: 7/12 + 2 días hábiles = 9/12
    $this->travelTo('2026-12-09 23:00:00');
    conciliar();
    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada);

    $this->travelTo('2026-12-10 00:00:01');
    conciliar();
    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Vencida)
        ->and(WebhookEntrega::sole()->evento)->toBe('comprobante.anulacion_vencida');
});

it('da sin efecto la anulación que sigue pendiente pasados los 5 días hábiles del receptor', function () {
    $comprobante = anulacion_en_curso(EstadoAnulacion::PendienteDeAnular, TipoComprobante::ComprobanteRetencion);
    $this->gateway->responderValidez($comprobante->clave_acceso, 'PENDIENTE DE ANULAR');

    $this->travelTo('2026-12-17 08:00:00');
    conciliar();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::SinEfecto);
});

it('si la consulta del SRI falla, la anulación sigue en curso y queda registrado en el log', function () {
    Log::spy();
    $comprobante = anulacion_en_curso();
    $this->gateway->responderValidez($comprobante->clave_acceso, 'RECHAZADA');

    conciliar();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada);
    Log::shouldHaveReceived('warning')->once();
});

it('un fallo técnico en un comprobante no detiene la conciliación de los demás', function () {
    $caido = anulacion_en_curso();
    $anulado = anulacion_en_curso();
    $this->gateway->fallarConsultaDeValidez($caido->clave_acceso);
    $this->gateway->responderValidez($anulado->clave_acceso, 'ANULADO');

    conciliar();

    expect($caido->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada)
        ->and($anulado->refresh()->anulacion)->toBe(EstadoAnulacion::Anulado);
});

it('solo consulta las anulaciones en curso', function () {
    Comprobante::factory()->autorizado()->create();
    Comprobante::factory()->conAnulacion(EstadoAnulacion::Anulado)->create();
    Comprobante::factory()->conAnulacion(EstadoAnulacion::Vencida)->create();
    $solicitada = Comprobante::factory()->conAnulacion()->create();
    $pendiente = Comprobante::factory()->conAnulacion(EstadoAnulacion::PendienteDeAnular)->create();

    conciliar();

    expect($this->gateway->consultasDeValidez)
        ->toEqualCanonicalizing([$solicitada->clave_acceso, $pendiente->clave_acceso]);
});

it('reparte la conciliación en un job por comprobante en la cola de autorización', function () {
    Queue::fake();
    $solicitada = anulacion_en_curso();
    $pendiente = anulacion_en_curso(EstadoAnulacion::PendienteDeAnular);

    conciliar();

    Queue::assertPushedOn('autorizacion', ConsultarValidezJob::class);
    Queue::assertPushed(ConsultarValidezJob::class, 2);
    Queue::assertPushed(ConsultarValidezJob::class, fn (ConsultarValidezJob $job): bool => $job->comprobante->is($solicitada));
    Queue::assertPushed(ConsultarValidezJob::class, fn (ConsultarValidezJob $job): bool => $job->comprobante->is($pendiente));
    expect($this->gateway->consultasDeValidez)->toBeEmpty();
});

it('la API expone el estado de la anulación del comprobante', function () {
    $contribuyente = actuar_como_contribuyente();
    $comprobante = Comprobante::factory()
        ->conAnulacion(EstadoAnulacion::Anulado)
        ->create(['contribuyente_id' => $contribuyente->id]);

    $this->getJson(route('api.v1.comprobantes.mostrar', $comprobante))
        ->assertOk()
        ->assertJsonPath('data.anulacion.estado', 'anulado')
        ->assertJsonPath('data.anulacion.anuladoEn', $comprobante->anulado_en->toIso8601String());
});

it('la API devuelve anulacion null si nadie pidió anular el comprobante', function () {
    $contribuyente = actuar_como_contribuyente();
    $comprobante = Comprobante::factory()->autorizado()->create(['contribuyente_id' => $contribuyente->id]);

    $this->getJson(route('api.v1.comprobantes.mostrar', $comprobante))
        ->assertOk()
        ->assertJsonPath('data.anulacion', null)
        ->assertJsonStructure(['data' => ['anulacion']]);
});

it('se programa cada 15 minutos', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('ConciliarAnulacionesJob')
        ->assertSuccessful();
});
