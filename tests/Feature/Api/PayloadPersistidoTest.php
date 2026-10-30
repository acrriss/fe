<?php

use App\Jobs\ProcesarComprobanteJob;
use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\RegistroDeEmision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * El payload validado se guarda cifrado mientras la emisión está
 * pendiente, para poder retomarla si se interrumpe; al resolverse se borra.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
});

it('la emisión asíncrona guarda el payload cifrado y el job no lo transporta', function () {
    actuar_como_contribuyente();
    Queue::fake();

    $respuesta = $this->postJson(
        route('api.v1.comprobantes.emitir', ['async' => 1]),
        payload_emision('factura'),
    )->assertStatus(202);

    $registro = Comprobante::where('uuid', $respuesta->json('data.id'))->first();
    $enBruto = DB::table('comprobantes')->where('id', $registro->id)->value('payload');
    $razonSocial = payload_comprobante('factura')['infoFactura']['razonSocialComprador'];

    expect($registro->payload)->toBe(payload_comprobante('factura'))
        ->and($enBruto)->not->toContain($razonSocial)
        ->and($respuesta->json('data'))->not->toHaveKey('payload');

    Queue::assertPushed(
        ProcesarComprobanteJob::class,
        fn (ProcesarComprobanteJob $job): bool => ! str_contains(serialize($job), $razonSocial),
    );
});

it('se borra al alcanzar cualquier estado distinto de pendiente', function (Closure $preparar) {
    actuar_como_contribuyente();
    Queue::fake();
    $preparar($this->gateway);

    $respuesta = $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'));

    expect(Comprobante::where('uuid', $respuesta->json('id'))->first()->payload)->toBeNull();
})->with([
    'autorizado' => fn () => fn (FakeSriGateway $gateway) => $gateway,
    'devuelto' => fn () => fn (FakeSriGateway $gateway) => $gateway->devolverComprobantes(),
    'no autorizado' => fn () => fn (FakeSriGateway $gateway) => $gateway->rechazarAutorizacion(),
    'recibido' => fn () => fn (FakeSriGateway $gateway) => $gateway->dejarEnProcesamiento(),
]);

it('también se borra en el fallo técnico definitivo', function () {
    $registro = registro_pendiente();

    new ProcesarComprobanteJob($registro)->failed(new RuntimeException('SRI caído'));

    expect($registro->refresh()->payload)->toBeNull();
});

it('el job emite cada tipo con el payload del registro', function (string $tipo) {
    $registro = registro_pendiente($tipo);

    new ProcesarComprobanteJob($registro)->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class));

    expect(Storage::get($registro->refresh()->xml_path))->toContain("<{$tipo} id=\"comprobante\"");
})->with(['factura', 'notaCredito', 'notaDebito', 'comprobanteRetencion', 'guiaRemision', 'liquidacionCompra']);

it('un pendiente sin payload falla con un error técnico explícito', function () {
    $registro = registro_pendiente();
    $registro->update(['payload' => null]);

    new ProcesarComprobanteJob($registro)->handle(app(EmitirComprobante::class), app(RegistroDeEmision::class));
})->throws(RuntimeException::class, 'no conserva el payload');

it('el job es único por comprobante', function () {
    $registro = registro_pendiente();

    expect(new ProcesarComprobanteJob($registro)->uniqueId())->toBe($registro->uuid);
});

it('el payload nunca se serializa con el modelo', function () {
    expect(registro_pendiente()->toArray())->not->toHaveKey('payload');
});
