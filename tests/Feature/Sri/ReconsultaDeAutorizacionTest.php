<?php

use App\Jobs\EnviarWebhookJob;
use App\Jobs\ProcesarComprobanteJob;
use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\BloqueoDeEmision;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\Registro\ResolverAutorizacionPendiente;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * §5.12 / §7.5: el SRI tiene hasta 24 h para resolver un comprobante
 * RECIBIDO. Las consultas de la emisión duran segundos; lo que quede EN
 * PROCESO se sigue consultando en segundo plano hasta resolverse.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
    Queue::fake();
});

function reconsultar(Comprobante $registro): ReconsultarAutorizacionJob
{
    $job = new ReconsultarAutorizacionJob($registro)->withFakeQueueInteractions();
    $job->handle(app(ResolverAutorizacionPendiente::class));

    return $job;
}

describe('la emisión deja programada la reconsulta', function () {
    it('el flujo síncrono guarda el XML del RECIBIDO y programa la reconsulta', function () {
        actuar_como_contribuyente();
        $this->gateway->dejarEnProcesamiento();

        $respuesta = $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'));

        $respuesta->assertUnprocessable()->assertJsonPath('etapa', 'autorizacion_pendiente');

        $registro = Comprobante::where('uuid', $respuesta->json('id'))->first();

        expect($registro->estado)->toBe(EstadoComprobante::Recibido)
            ->and($registro->xml_path)->toBe("comprobantes/{$registro->clave_acceso}.xml");
        // el XML ya está en el SRI: se conserva para cuando llegue la autorización
        expect(Storage::get($registro->xml_path))->toContain("<claveAcceso>{$registro->clave_acceso}</claveAcceso>");

        Queue::assertPushed(
            ReconsultarAutorizacionJob::class,
            fn (ReconsultarAutorizacionJob $job): bool => $job->registro->is($registro) && $job->delay === 30,
        );
    });

    it('la programa cuando recepción responde 70 (clave en procesamiento) y el SRI aún no autoriza', function () {
        actuar_como_contribuyente();
        $this->gateway->devolverEnRecepcion('70', 'CLAVE DE ACCESO EN PROCESAMIENTO')->dejarEnProcesamiento();

        $respuesta = $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'));

        // no se reenvía ni queda devuelto (nota 2, §9.18): la reconsulta lo resuelve
        $respuesta->assertUnprocessable()->assertJsonPath('etapa', 'autorizacion_pendiente');
        $registro = Comprobante::where('uuid', $respuesta->json('id'))->sole();

        expect($registro->estado)->toBe(EstadoComprobante::Recibido);
        Queue::assertPushed(ReconsultarAutorizacionJob::class, fn (ReconsultarAutorizacionJob $job): bool => $job->registro->is($registro));
    });

    it('el flujo asíncrono también la programa', function () {
        $this->gateway->dejarEnProcesamiento();
        $registro = registro_pendiente();

        new ProcesarComprobanteJob($registro)->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class));

        expect($registro->refresh()->estado)->toBe(EstadoComprobante::Recibido);
        Queue::assertPushed(ReconsultarAutorizacionJob::class, 1);
    });

    it('un comprobante resuelto en la emisión no programa reconsulta', function (Closure $preparar) {
        actuar_como_contribuyente();
        $preparar($this->gateway);

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'));

        Queue::assertNotPushed(ReconsultarAutorizacionJob::class);
    })->with([
        'autorizado' => fn () => fn (FakeSriGateway $gateway) => $gateway,
        'devuelto' => fn () => fn (FakeSriGateway $gateway) => $gateway->devolverComprobantes(),
        'no autorizado' => fn () => fn (FakeSriGateway $gateway) => $gateway->rechazarAutorizacion(),
    ]);
});

describe('la reconsulta', function () {
    it('completa el registro cuando el SRI autoriza y lo notifica por webhook', function () {
        $registro = comprobante_recibido();
        WebhookEndpoint::factory()->deContribuyente($registro->contribuyente)->create();

        reconsultar($registro)->assertNotReleased();

        $registro->refresh();

        expect($registro->estado)->toBe(EstadoComprobante::Autorizado)
            ->and($registro->numero_autorizacion)->toBe($registro->clave_acceso)
            ->and($registro->autorizado_en)->not->toBeNull()
            ->and($registro->xml_path)->toBe("comprobantes/{$registro->clave_acceso}.xml")
            ->and((string) $this->gateway->claveConsultada)->toBe($registro->clave_acceso);

        Queue::assertPushed(EnviarWebhookJob::class, 1);
        expect(WebhookEntrega::sole()->evento)->toBe('comprobante.autorizado');
    });

    it('una vez autorizado, el XML y el RIDE quedan descargables', function () {
        $contribuyente = actuar_como_contribuyente();
        $registro = comprobante_recibido(['contribuyente_id' => $contribuyente->id]);

        reconsultar($registro);

        $this->get(route('api.v1.comprobantes.xml', $registro))
            ->assertSuccessful();
    });

    it('lo marca no autorizado con los mensajes del SRI, y queda reintentable', function () {
        $this->gateway->rechazarAutorizacion();
        $registro = comprobante_recibido();

        reconsultar($registro)->assertNotReleased();

        $registro->refresh();

        expect($registro->estado)->toBe(EstadoComprobante::NoAutorizado)
            ->and(implode(' ', $registro->mensajes))->toContain('CLAVE ACCESO REGISTRADA');
    });

    it('mientras el SRI siga EN PROCESO, se libera a la cola con la siguiente espera', function () {
        $this->gateway->dejarEnProcesamiento();
        $registro = comprobante_recibido();

        reconsultar($registro)->assertReleased(delay: 60);

        expect($registro->refresh()->estado)->toBe(EstadoComprobante::Recibido);
    });

    it('no consulta al SRI si el comprobante ya no está RECIBIDO', function () {
        $registro = Comprobante::factory()->autorizado()->create();

        reconsultar($registro)->assertNotReleased();

        expect($this->gateway->consultasDeAutorizacion)->toBe(0);
    });

    it('la ventana de 24 h se cuenta desde que quedó RECIBIDO', function () {
        $registro = comprobante_recibido();
        $this->travel(3)->hours();

        $limite = new ReconsultarAutorizacionJob($registro)->retryUntil();

        expect($limite->getTimestamp())->toBe($registro->updated_at->addHours(24)->getTimestamp());
    });

    it('agotada la ventana, sigue RECIBIDO con la indicación de verificarlo', function () {
        $registro = comprobante_recibido(['mensajes' => ['El SRI no resolvió la autorización tras 5 intentos.']]);

        new ReconsultarAutorizacionJob($registro)->failed(null);

        $registro->refresh();

        expect($registro->estado)->toBe(EstadoComprobante::Recibido)
            ->and($registro->mensajes)->toHaveCount(2)
            ->and($registro->mensajes[1])->toContain('verifique el comprobante con su clave de acceso');
        Queue::assertNotPushed(EnviarWebhookJob::class);
    });

    it('es única por comprobante y comparte el bloqueo de la emisión', function () {
        $registro = comprobante_recibido();

        $reconsulta = new ReconsultarAutorizacionJob($registro);
        $bloqueoReconsulta = $reconsulta->middleware()[0];
        $bloqueoEmision = new ProcesarComprobanteJob($registro)->middleware()[0];

        expect($reconsulta->uniqueId())->toBe($registro->uuid)
            ->and($bloqueoReconsulta->key)->toBe("emision:{$registro->uuid}")
            ->and($bloqueoReconsulta->key)->toBe($bloqueoEmision->key)
            ->and($bloqueoReconsulta->shareKey)->toBeTrue()
            ->and($bloqueoEmision->shareKey)->toBeTrue();
    });
});

describe('entregas duplicadas de la emisión asíncrona', function () {
    it('no reenvía al SRI un registro que ya no está pendiente', function () {
        $registro = Comprobante::factory()
            ->for(Contribuyente::factory()->conCertificado(), 'contribuyente')
            ->autorizado()
            ->create();

        new ProcesarComprobanteJob($registro)->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class));

        expect($this->gateway->xmlRecibido)->toBeNull()
            ->and($registro->refresh()->estado)->toBe(EstadoComprobante::Autorizado);
    });

    it('failed() no pisa el resultado que otra entrega ya registró', function () {
        $registro = Comprobante::factory()->autorizado()->create();

        new ProcesarComprobanteJob($registro)
            ->failed(new RuntimeException('timeout'));

        expect($registro->refresh()->estado)->toBe(EstadoComprobante::Autorizado);
    });
});

/**
 * Ejecuta el job a través de su middleware, como lo haría el worker
 * (Queue::fake() intercepta incluso dispatchSync).
 */
function procesar_con_middleware(ProcesarComprobanteJob $job): void
{
    app(Pipeline::class)
        ->send($job->withFakeQueueInteractions())
        ->through($job->middleware())
        ->then(fn (ProcesarComprobanteJob $job) => $job->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class)));
}

describe('el candado de la emisión', function () {
    it('un job que encuentra la emisión en curso se descarta sin tocar el SRI', function () {
        $registro = registro_pendiente();
        $candado = Cache::lock(BloqueoDeEmision::clave($registro), 60);
        $candado->get(); // otro proceso (p. ej. el flujo síncrono) la está emitiendo

        procesar_con_middleware(new ProcesarComprobanteJob($registro));

        expect($this->gateway->xmlRecibido)->toBeNull()
            ->and($registro->refresh()->estado)->toBe(EstadoComprobante::Pendiente);

        $candado->release();
        procesar_con_middleware(new ProcesarComprobanteJob($registro));

        expect($registro->refresh()->estado)->toBe(EstadoComprobante::Autorizado);
    });

    it('el flujo síncrono no emite si otro proceso tiene el candado', function () {
        $contribuyente = actuar_como_contribuyente();
        $registro = Comprobante::factory()->create([
            'contribuyente_id' => $contribuyente->id,
            'estado' => EstadoComprobante::Fallido,
        ]);
        Cache::lock(BloqueoDeEmision::clave($registro), 60)->get();

        $this->postJson(route('api.v1.comprobantes.reintentar', $registro), payload_emision('factura'))
            ->assertConflict()
            ->assertJsonPath('codigo', 'emision_en_curso')
            ->assertHeader('Retry-After', '5');

        expect($this->gateway->xmlRecibido)->toBeNull();
    });

    it('jobs y flujo síncrono comparten la misma clave de candado', function () {
        $registro = registro_pendiente();
        $bloqueo = ProcesarComprobanteJob::bloqueo($registro);

        expect($bloqueo->getLockKey(new ProcesarComprobanteJob($registro)))->toBe(BloqueoDeEmision::clave($registro))
            ->and($bloqueo->getLockKey(new ReconsultarAutorizacionJob($registro)))->toBe(BloqueoDeEmision::clave($registro))
            ->and(new ProcesarComprobanteJob($registro)->middleware()[0]->releaseAfter)->toBeNull();
    });
});
