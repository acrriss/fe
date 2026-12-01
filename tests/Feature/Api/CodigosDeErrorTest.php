<?php

use App\Http\Middleware\ResolverContribuyente;
use App\Models\ClaveIdempotencia;
use App\Models\Comprobante;
use App\Models\Plan;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

/*
 * Cada error que el integrador debe distinguir trae un `codigo` estable:
 * así no depende del texto de `message`, que puede cambiar.
 */

beforeEach(function () {
    $this->app->instance(SriGateway::class, new FakeSriGateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
});

describe('409 de la emisión', function () {
    it('distingue la clave de acceso registrada y trae el id del existente', function () {
        actuar_como_contribuyente();
        $clave = (string) clave_acceso_de_prueba('factura');

        $primera = $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision_con_clave('factura', $clave));

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision_con_clave('factura', $clave))
            ->assertConflict()
            ->assertJsonPath('codigo', 'clave_acceso_registrada')
            ->assertJsonPath('id', $primera->json('id'));
    });

    it('distingue la Idempotency-Key en curso y sugiere cuándo reintentar', function () {
        $contribuyente = actuar_como_contribuyente();
        ClaveIdempotencia::factory()->create([
            'contribuyente_id' => $contribuyente->id,
            'clave' => 'venta-8842',
            'huella' => 'x',
        ]);

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'), ['Idempotency-Key' => 'venta-8842'])
            ->assertConflict()
            ->assertJsonPath('codigo', 'idempotencia_en_curso')
            ->assertHeader('Retry-After', '5');
    });

    it('distingue la Idempotency-Key reutilizada con otro payload', function () {
        actuar_como_contribuyente();
        $otroPayload = payload_emision('factura');
        $otroPayload['factura']['infoTributaria']['secuencial'] = '000000999';

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'), ['Idempotency-Key' => 'venta-8842'])
            ->assertSuccessful();

        $this->postJson(route('api.v1.comprobantes.emitir'), $otroPayload, ['Idempotency-Key' => 'venta-8842'])
            ->assertConflict()
            ->assertJsonPath('codigo', 'idempotencia_payload_distinto')
            ->assertHeaderMissing('Retry-After');
    });

    it('distingue el contribuyente sin certificado', function () {
        actuar_como_contribuyente(conCertificado: false);

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))
            ->assertConflict()
            ->assertJsonPath('codigo', 'certificado_no_configurado');
    });
});

it('distingue el reintento de un comprobante cuyo estado no lo admite', function () {
    $contribuyente = actuar_como_contribuyente();
    $autorizado = Comprobante::factory()->create([
        'contribuyente_id' => $contribuyente->id,
        'estado' => EstadoComprobante::Autorizado,
    ]);

    $this->postJson(route('api.v1.comprobantes.reintentar', $autorizado), payload_emision('factura'))
        ->assertConflict()
        ->assertJsonPath('codigo', 'estado_no_reintentable');
});

describe('429', function () {
    it('distingue la cuota del plan agotada y dice cuándo se renueva', function () {
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(23, 0));
        actuar_como_contribuyente(atributos: [
            'plan_id' => Plan::factory()->create(['cuota_mensual' => 0])->id,
        ]);

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))
            ->assertTooManyRequests()
            ->assertJsonPath('codigo', 'cuota_agotada')
            // una hora hasta el 1 de diciembre
            ->assertHeader('Retry-After', '3600');
    });

    it('distingue el pool del partner agotado del sublímite del gestionado', function () {
        $partner = actuar_como_partner(['cuota_mensual' => 1]);
        $gestionado = contribuyente_gestionado($partner);
        Comprobante::factory()->create(['contribuyente_id' => $gestionado->id]);

        $this->postJson(
            route('api.v1.comprobantes.emitir'),
            payload_emision('factura'),
            [ResolverContribuyente::CABECERA => $gestionado->uuid],
        )->assertTooManyRequests()
            ->assertJsonPath('codigo', 'cuota_agotada');

        $partner->update(['cuota_mensual' => 100]);
        $gestionado->update(['limite_mensual' => 1]);

        $this->postJson(
            route('api.v1.comprobantes.emitir'),
            payload_emision('factura'),
            [ResolverContribuyente::CABECERA => $gestionado->uuid],
        )->assertTooManyRequests()
            ->assertJsonPath('codigo', 'sublimite_agotado')
            ->assertHeader('Retry-After');
    });

    it('distingue el límite por minuto y conserva las cabeceras del limitador', function () {
        actuar_como_contribuyente();
        RateLimiter::for('api', fn (): Limit => Limit::perMinute(1));

        $this->postJson(route('api.v1.comprobantes.emitir'), [])->assertUnprocessable();

        $this->postJson(route('api.v1.comprobantes.emitir'), [])
            ->assertTooManyRequests()
            ->assertJsonPath('codigo', 'limite_por_minuto')
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Remaining', '0');
    });
});
