<?php

use App\Jobs\ProcesarComprobanteJob;
use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
    $this->contribuyente = actuar_como_contribuyente();
    $this->clave = (string) clave_acceso_de_prueba('factura');
});

it('emite con la clave de acceso que construyó el integrador (§5.2)', function () {
    $respuesta = $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $this->clave),
    );

    $respuesta->assertSuccessful()
        ->assertJsonPath('emitido', true)
        ->assertJsonPath('claveAcceso', $this->clave);

    expect(Comprobante::sole()->clave_acceso)->toBe($this->clave)
        ->and((string) $this->gateway->claveConsultada)->toBe($this->clave)
        ->and(base64_decode($respuesta->json('xmlFirmado')))->toContain("<claveAcceso>{$this->clave}</claveAcceso>");
});

it('en modo asíncrono responde 202 con la clave del integrador y el job emite con ella', function () {
    Queue::fake();

    $this->postJson(
        route('api.v1.comprobantes.emitir', ['async' => 1]),
        payload_emision_con_clave('factura', $this->clave),
    )->assertStatus(202)->assertJsonPath('data.claveAcceso', $this->clave);

    Queue::assertPushed(
        ProcesarComprobanteJob::class,
        fn (ProcesarComprobanteJob $job): bool => $job->registro->clave_acceso === $this->clave,
    );
});

it('genera la clave cuando el payload la trae vacía', function () {
    $respuesta = $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', ''),
    );

    $respuesta->assertSuccessful();

    // mismo prefijo que la de prueba, pero con un código numérico sorteado
    expect($respuesta->json('claveAcceso'))->toMatch('/^\d{49}$/')
        ->toStartWith(substr($this->clave, 0, 39));
});

it('rechaza una clave mal formada: :dataset', function (Closure $clave) {
    $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $clave($this->clave)),
    )->assertUnprocessable()->assertJsonValidationErrors(['comprobante']);

    expect(Comprobante::count())->toBe(0);
})->with([
    'dígito verificador incorrecto' => [fn (string $clave): string => substr($clave, 0, 48).(((int) $clave[48] + 1) % 10)],
    'longitud distinta de 49' => [fn (string $clave): string => substr($clave, 0, 48)],
    'caracteres no numéricos' => [fn (string $clave): string => 'A'.substr($clave, 1)],
]);

it('rechaza una clave que no corresponde al comprobante: :dataset', function (int $desde, string $valor) {
    $clave = clave_acceso_alterada($this->clave, $desde, $valor);

    $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $clave),
    )->assertUnprocessable()->assertJsonValidationErrors(['comprobante']);

    // rechazada antes de registrar: no consume cuota
    expect(Comprobante::count())->toBe(0);
})->with([
    'fecha' => [0, '11072026'],
    'tipo de comprobante' => [8, '04'],
    'RUC' => [10, '1790012345001'],
    'ambiente' => [23, '2'],
    'establecimiento' => [24, '002'],
    'punto de emisión' => [27, '002'],
    'secuencial' => [30, '000000999'],
    'tipo de emisión' => [47, '2'],
]);

it('acepta cualquier código numérico: es potestad del emisor (§5.2)', function () {
    $clave = clave_acceso_alterada($this->clave, 39, '00000000');

    $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $clave),
    )->assertSuccessful()->assertJsonPath('claveAcceso', $clave);
});

it('responde 409 con el id del comprobante que ya tiene la clave', function () {
    $primera = $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $this->clave),
    )->assertSuccessful();

    $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $this->clave),
    )->assertConflict()
        ->assertJsonPath('id', $primera->json('id'))
        ->assertJsonPath('claveAcceso', $this->clave);

    expect(Comprobante::count())->toBe(1);
});

it('el 409 de una clave repetida no expone el id de un comprobante ajeno', function () {
    Comprobante::factory()->create(['clave_acceso' => $this->clave]);

    $this->postJson(
        route('api.v1.comprobantes.emitir'),
        payload_emision_con_clave('factura', $this->clave),
    )->assertConflict()->assertJsonPath('id', null);
});
