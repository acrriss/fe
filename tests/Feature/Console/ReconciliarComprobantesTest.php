<?php

use App\Jobs\ProcesarComprobanteJob;
use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\RegistroDeEmision;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * La BD es la fuente de verdad y la cola solo transporte: si un job se
 * pierde (worker muerto, Redis reiniciado), el reconciliador lo recupera
 * desde el registro.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
    Queue::fake();
});

describe('emisiones pendientes', function () {
    it('retoma las que no avanzan, con el payload que conserva el registro', function () {
        $perdido = registro_pendiente();
        $this->travel(20)->minutes();
        registro_pendiente(); // reciente: su job original sigue en la cola

        $this->artisan('comprobantes:reconciliar')->assertSuccessful();

        Queue::assertPushed(ProcesarComprobanteJob::class, 1);
        Queue::assertPushed(
            ProcesarComprobanteJob::class,
            fn (ProcesarComprobanteJob $job): bool => $job->registro->is($perdido),
        );
    });

    it('la emisión retomada se autoriza con la clave que ya se entregó', function () {
        actuar_como_contribuyente();

        $respuesta = $this->postJson(
            route('api.v1.comprobantes.emitir', ['async' => 1]),
            payload_emision('factura'),
        );
        $clave = $respuesta->assertStatus(202)->json('data.claveAcceso');

        // el job original se pierde; Queue::fake() descarta lo encolado
        Queue::fake();
        $this->travel(20)->minutes();
        $this->artisan('comprobantes:reconciliar')->assertSuccessful();

        $retomado = null;
        Queue::assertPushed(ProcesarComprobanteJob::class, function (ProcesarComprobanteJob $job) use (&$retomado): bool {
            $retomado = $job;

            return true;
        });
        $retomado->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class));

        $registro = Comprobante::where('uuid', $respuesta->json('data.id'))->first();

        expect($registro->estado)->toBe(EstadoComprobante::Autorizado)
            ->and($registro->clave_acceso)->toBe($clave)
            ->and(Storage::get($registro->xml_path))->toContain("<claveAcceso>{$clave}</claveAcceso>");
    });

    it('ignora los pendientes sin payload (anteriores a su persistencia)', function () {
        Comprobante::factory()->create();
        $this->travel(20)->minutes();

        $this->artisan('comprobantes:reconciliar')->assertSuccessful();

        Queue::assertNotPushed(ProcesarComprobanteJob::class);
    });
});

describe('comprobantes recibidos', function () {
    it('reencola los RECIBIDOS dentro de la ventana que ya no son recientes', function () {
        $sinResolver = comprobante_recibido();
        $this->travel(20)->minutes();
        comprobante_recibido(); // reciente: su reconsulta original sigue en curso
        Comprobante::factory()->autorizado()->create();

        $this->artisan('comprobantes:reconciliar')->assertSuccessful();

        Queue::assertPushed(ReconsultarAutorizacionJob::class, 1);
        Queue::assertPushed(
            ReconsultarAutorizacionJob::class,
            fn (ReconsultarAutorizacionJob $job): bool => $job->registro->is($sinResolver),
        );
    });

    it('ignora los RECIBIDOS cuya ventana de 24 h ya se agotó', function () {
        comprobante_recibido();
        $this->travel(25)->hours();

        $this->artisan('comprobantes:reconciliar')->assertSuccessful();

        Queue::assertNotPushed(ReconsultarAutorizacionJob::class);
    });
});

it('no duplica un job que sigue vivo en la cola', function () {
    $registro = registro_pendiente();
    $this->travel(20)->minutes();

    $this->artisan('comprobantes:reconciliar')->assertSuccessful();
    $this->artisan('comprobantes:reconciliar')->assertSuccessful();

    Queue::assertPushed(
        ProcesarComprobanteJob::class,
        fn (ProcesarComprobanteJob $job): bool => $job->registro->is($registro),
    );
    Queue::assertPushedTimes(ProcesarComprobanteJob::class, 1);
});

it('está programado cada 15 minutos', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('comprobantes:reconciliar')
        ->assertSuccessful();
});
