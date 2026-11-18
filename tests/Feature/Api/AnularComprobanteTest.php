<?php

use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Sri\Actions\ConstruirXml;
use App\Sri\Contracts\SriGateway;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Enums\TipoComprobante;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * POST /comprobantes/{id}/anular: el integrador avisa que anula el
 * comprobante en SRI en Línea y fe concilia con la consulta de validez
 * (§8). Res. NAC-DGERCGC25-00000014, reformada por la -00000017.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    config()->set('sri.anulacion.margen_dias_habiles', 2);
    Storage::fake();
    Queue::fake();

    // emitido el martes 17/11/2026: límite en línea el lunes 7/12
    $this->travelTo('2026-11-17 10:00:00');
    $this->contribuyente = actuar_como_contribuyente();
});

/**
 * Comprobante autorizado del contribuyente autenticado, con su XML.
 *
 * @param  array<string, mixed>  $atributos
 */
function comprobante_autorizado(Contribuyente $contribuyente, array $payload, array $atributos = []): Comprobante
{
    $comprobante = Comprobante::factory()->autorizado()->create([
        'contribuyente_id' => $contribuyente->id,
        ...$atributos,
    ]);

    $factura = FacturaData::from($payload);
    $factura->infoTributaria->claveAcceso = clave_acceso_de_prueba();
    Storage::put("comprobantes/{$comprobante->clave_acceso}.xml", ConstruirXml::render($factura));
    $comprobante->update(['xml_path' => "comprobantes/{$comprobante->clave_acceso}.xml"]);

    return $comprobante;
}

function anular(Comprobante $comprobante): TestResponse
{
    return test()->postJson(route('api.v1.comprobantes.anular', $comprobante));
}

it('responde 202 con la anulación solicitada mientras el SRI aún lo ve autorizado', function () {
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());

    anular($comprobante)
        ->assertAccepted()
        ->assertJsonPath('data.id', $comprobante->uuid)
        ->assertJsonPath('data.anulacion.estado', 'solicitada')
        ->assertJsonPath('data.anulacion.anuladoEn', null);

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada)
        ->and($this->gateway->consultasDeValidez)->toBe([$comprobante->clave_acceso]);
});

it('responde 200 anulado si el emisor ya lo anuló en SRI en Línea, y lo notifica', function () {
    WebhookEndpoint::factory()->deContribuyente($this->contribuyente)->create();
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());
    $this->gateway->responderValidez($comprobante->clave_acceso, 'ANULADO');

    anular($comprobante)
        ->assertOk()
        ->assertJsonPath('data.anulacion.estado', 'anulado');

    expect(WebhookEntrega::query()->orderBy('id')->pluck('evento')->all())
        ->toBe(['comprobante.anulacion_solicitada', 'comprobante.anulado']);
});

it('publica comprobante.anulacion_solicitada al registrar la solicitud', function () {
    WebhookEndpoint::factory()->deContribuyente($this->contribuyente)->create();
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());

    anular($comprobante)->assertAccepted();

    $entrega = WebhookEntrega::sole();
    expect($entrega->evento)->toBe('comprobante.anulacion_solicitada')
        ->and($entrega->payload['datos']['id'])->toBe($comprobante->uuid)
        ->and($entrega->payload['datos']['anulacion'])->toBe(['estado' => 'solicitada', 'anuladoEn' => null]);
});

it('no vuelve a publicar la solicitud al repetir el aviso de una anulación en curso', function () {
    WebhookEndpoint::factory()->deContribuyente($this->contribuyente)->create();
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());

    anular($comprobante)->assertAccepted();
    anular($comprobante)->assertAccepted();

    expect(WebhookEntrega::count())->toBe(1);
});

it('una solicitud rechazada por la normativa no publica nada', function () {
    WebhookEndpoint::factory()->deContribuyente($this->contribuyente)->create();
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura());

    anular($comprobante)->assertUnprocessable();

    expect(WebhookEntrega::count())->toBe(0);
});

it('queda solicitada si el SRI no responde: la conciliación programada la sigue', function () {
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());
    $this->gateway->fallarConsultaDeValidez($comprobante->clave_acceso);

    anular($comprobante)->assertAccepted();

    expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada);
});

it('es idempotente: repetir el aviso de una anulación en curso no vuelve a consultar', function () {
    $comprobante = Comprobante::factory()
        ->conAnulacion(EstadoAnulacion::PendienteDeAnular)
        ->create(['contribuyente_id' => $this->contribuyente->id]);

    anular($comprobante)
        ->assertAccepted()
        ->assertJsonPath('data.anulacion.estado', 'pendiente_de_anular');

    expect($this->gateway->consultasDeValidez)->toBeEmpty();
});

it('permite pedir de nuevo una anulación que quedó sin efecto', function () {
    $comprobante = Comprobante::factory()
        ->conAnulacion(EstadoAnulacion::SinEfecto)
        ->create(['contribuyente_id' => $this->contribuyente->id, 'tipo' => TipoComprobante::NotaCredito]);
    $this->gateway->responderValidez($comprobante->clave_acceso, 'PENDIENTE DE ANULAR');

    anular($comprobante)
        ->assertAccepted()
        ->assertJsonPath('data.anulacion.estado', 'pendiente_de_anular');
});

it('rechaza con 422 la factura a consumidor final (Art. 3)', function () {
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura());

    anular($comprobante)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['anulacion' => 'consumidor final']);

    expect($comprobante->refresh()->anulacion)->toBeNull()
        ->and($this->gateway->consultasDeValidez)->toBeEmpty();
});

it('rechaza con 422 fuera de plazo y sugiere la nota de crédito en una factura', function () {
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());

    // límite 7/12 + margen de 2 días hábiles
    $this->travelTo('2026-12-10 00:00:01');

    anular($comprobante)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['anulacion' => 'venció el 07/12/2026'])
        ->assertJsonFragment(['message' => 'El plazo para anular en línea venció el 07/12/2026: día 7 del mes siguiente a la emisión (Res. NAC-DGERCGC25-00000014, Art. 3). Emita una nota de crédito que lo referencie (Art. 2).']);
});

it('fuera de plazo, una retención ya no tiene alternativa: solo se anula en línea (Art. 2)', function () {
    $comprobante = Comprobante::factory()->autorizado()->create([
        'contribuyente_id' => $this->contribuyente->id,
        'tipo' => TipoComprobante::ComprobanteRetencion,
    ]);
    $this->travelTo('2026-12-10 00:00:01');

    anular($comprobante)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['anulacion' => 'solo se anulan en línea']);
});

it('acepta el aviso dentro del margen posterior al día 7, por si fue feriado', function () {
    $comprobante = comprobante_autorizado($this->contribuyente, payload_factura_a_comprador_identificado());
    $this->travelTo('2026-12-09 18:00:00');

    anular($comprobante)->assertAccepted();
});

it('responde 409 si el comprobante no está autorizado', function (EstadoComprobante $estado) {
    $comprobante = Comprobante::factory()->create([
        'contribuyente_id' => $this->contribuyente->id,
        'estado' => $estado,
    ]);

    anular($comprobante)
        ->assertConflict()
        ->assertJsonPath('message', fn (string $mensaje): bool => str_contains($mensaje, "estado actual: {$estado->value}"));
})->with([EstadoComprobante::Pendiente, EstadoComprobante::Devuelto, EstadoComprobante::NoAutorizado]);

it('responde 409 si el comprobante ya está anulado', function () {
    $comprobante = Comprobante::factory()
        ->conAnulacion(EstadoAnulacion::Anulado)
        ->create(['contribuyente_id' => $this->contribuyente->id]);

    anular($comprobante)
        ->assertConflict()
        ->assertJsonPath('message', 'El comprobante ya está anulado en el SRI.');
});

it('responde 404 con el comprobante de otro contribuyente', function () {
    $ajeno = Comprobante::factory()->autorizado()->create();

    anular($ajeno)->assertNotFound();

    expect($ajeno->refresh()->anulacion)->toBeNull();
});
