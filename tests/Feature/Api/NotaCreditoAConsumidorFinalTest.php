<?php

use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Storage;

/*
 * Una factura a consumidor final no admite nota de crédito (Res.
 * NAC-DGERCGC25-00000014, Art. 3), y el SRI rechaza la nota cuyo comprador
 * es consumidor final (error 69). Verificado en celcer el 18/11/2026: el
 * SRI rechaza el comprador 07, pero autoriza una nota con comprador
 * identificado sobre una factura a consumidor final. fe cierra ese hueco
 * con las facturas que emitió.
 *
 * payload_nota_credito() modifica la factura 001-001-000000001 del
 * 01/07/2026.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
    $this->contribuyente = actuar_como_contribuyente();
});

/**
 * La factura que modifica payload_nota_credito(), con el comprador del
 * payload dado.
 *
 * @param  array<string, mixed>  $payload
 */
function factura_modificada_por_la_nota(array $payload): Comprobante
{
    test()->travelTo('2026-07-01 10:00:00');
    $factura = factura_autorizada(test()->contribuyente, $payload, ['secuencial' => '000000001']);
    test()->travelBack();

    return $factura;
}

/**
 * @param  array<string, mixed>  $infoNotaCredito
 * @return array<string, mixed>
 */
function nota_credito_con(array $infoNotaCredito): array
{
    $payload = payload_emision('notaCredito');
    $payload['notaCredito']['infoNotaCredito'] = [...$payload['notaCredito']['infoNotaCredito'], ...$infoNotaCredito];

    return $payload;
}

it('rechaza con 422 una nota de crédito a consumidor final, sin registrarla ni enviarla al SRI', function () {
    $this->postJson(route('api.v1.comprobantes.emitir'), nota_credito_con([
        'tipoIdentificacionComprador' => '07',
        'razonSocialComprador' => 'CONSUMIDOR FINAL',
        'identificacionComprador' => '9999999999999',
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['comprobante' => 'no se emite a consumidor final']);

    expect(Comprobante::query()->count())->toBe(0);
});

it('rechaza con 422 una nota de crédito sobre una factura a consumidor final emitida por fe', function () {
    factura_modificada_por_la_nota(payload_factura());

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('notaCredito'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'comprobante' => 'La factura 001-001-000000001 se emitió a consumidor final y no admite nota de crédito',
        ]);

    expect(Comprobante::query()->where('tipo', TipoComprobante::NotaCredito)->count())->toBe(0);
});

it('emite la nota de crédito sobre una factura a comprador identificado', function () {
    factura_modificada_por_la_nota(payload_factura_a_comprador_identificado());

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('notaCredito'))
        ->assertSuccessful()
        ->assertJsonPath('emitido', true);
});

it('emite la nota de crédito cuando la factura no la emitió fe: no hay cómo saber su comprador', function () {
    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('notaCredito'))
        ->assertSuccessful()
        ->assertJsonPath('emitido', true);
});

it('solo cruza con la factura del número y la fecha que cita la nota', function (array $infoNotaCredito) {
    factura_modificada_por_la_nota(payload_factura());

    $this->postJson(route('api.v1.comprobantes.emitir'), nota_credito_con($infoNotaCredito))
        ->assertSuccessful()
        ->assertJsonPath('emitido', true);
})->with([
    'otro secuencial' => [['numDocModificado' => '001-001-000000002']],
    'otra fecha' => [['fechaEmisionDocSustento' => '02/07/2026']],
]);

it('ignora una factura a consumidor final que no quedó autorizada', function () {
    factura_modificada_por_la_nota(payload_factura())->update(['estado' => 'no_autorizado']);

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('notaCredito'))
        ->assertSuccessful();
});
