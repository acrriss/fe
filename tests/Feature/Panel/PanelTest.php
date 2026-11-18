<?php

use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\Plan;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Sri\Contracts\SriGateway;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Enums\RegimenRimpe;
use App\Sri\Gateways\FakeSriGateway;
use App\Sri\Ride\LogoRide;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    Storage::fake();
});

/**
 * Usuario de panel (sesión web) perteneciente a un contribuyente.
 */
function entrar_al_panel(array $atributosContribuyente = []): Contribuyente
{
    $contribuyente = Contribuyente::factory()->conCertificado()->create($atributosContribuyente);
    $user = User::factory()->create(['contribuyente_id' => $contribuyente->id]);

    test()->actingAs($user);

    return $contribuyente;
}

describe('inicio', function () {
    it('muestra consumo, plan y últimas emisiones', function () {
        $plan = Plan::factory()->create(['nombre' => 'Emprendedor', 'cuota_mensual' => 100]);
        $contribuyente = entrar_al_panel(['plan_id' => $plan->id]);
        Comprobante::factory()->count(3)->autorizado()->create(['contribuyente_id' => $contribuyente->id]);

        $this->get(route('panel.inicio'))->assertInertia(
            fn (Assert $page) => $page
                ->component('Panel/Inicio')
                ->where('consumo.emisionesDelMes', 3)
                ->where('consumo.cuotaMensual', 100)
                ->where('consumo.plan', 'Emprendedor')
                ->where('totales.autorizados', 3)
                ->has('ultimos.data', 3),
        );
    });
});

describe('comprobantes', function () {
    it('lista solo los comprobantes del contribuyente', function () {
        Comprobante::factory()->count(2)->create(); // ajenos
        $contribuyente = entrar_al_panel();
        Comprobante::factory()->autorizado()->create([
            'contribuyente_id' => $contribuyente->id,
            'secuencial' => '000000042',
        ]);

        $this->get(route('panel.comprobantes'))->assertInertia(
            fn (Assert $page) => $page
                ->component('Panel/Comprobantes')
                ->has('comprobantes.data', 1)
                ->where('comprobantes.data.0.secuencial', '000000042'),
        );
    });

    it('descarga el XML autorizado del comprobante propio', function () {
        $contribuyente = entrar_al_panel();
        $registro = Comprobante::factory()->autorizado()->create(['contribuyente_id' => $contribuyente->id]);
        Storage::put($path = "comprobantes/{$registro->clave_acceso}.xml", '<factura/>');
        $registro->update(['xml_path' => $path]);

        $respuesta = $this->get(route('panel.comprobantes.xml', $registro));

        $respuesta->assertSuccessful()
            ->assertDownload("{$registro->clave_acceso}.xml");

        // el mismo documento que sirve la API: es el que el contribuyente
        // está obligado a conservar 7 años, y el que su contador importa
        $xml = simplexml_load_string($respuesta->getContent());
        expect($xml->getName())->toBe('autorizacion')
            ->and((string) $xml->estado)->toBe('AUTORIZADO');
    });

    it('no ofrece el XML de un comprobante que el SRI no autorizó', function () {
        $contribuyente = entrar_al_panel();
        $registro = Comprobante::factory()->create(['contribuyente_id' => $contribuyente->id]);
        Storage::put($path = "comprobantes/{$registro->clave_acceso}.xml", '<factura/>');
        $registro->update(['xml_path' => $path]);

        $this->get(route('panel.comprobantes.xml', $registro))->assertStatus(409);
    });

    it('no descarga XML ajeno', function () {
        $ajeno = Comprobante::factory()->autorizado()->create(['xml_path' => 'x.xml']);
        entrar_al_panel();

        $this->get(route('panel.comprobantes.xml', $ajeno))->assertNotFound();
    });
});

describe('tokens', function () {
    it('crea un token y lo muestra una sola vez', function () {
        entrar_al_panel();

        $this->post(route('panel.tokens.store'), ['nombre' => 'ERP contable'])
            ->assertRedirect(route('panel.tokens'))
            ->assertSessionHas('token');

        $this->get(route('panel.tokens'))->assertInertia(
            fn (Assert $page) => $page
                ->component('Panel/Tokens')
                ->has('tokens', 1)
                ->where('tokens.0.nombre', 'ERP contable'),
        );
    });

    it('revoca un token', function () {
        $contribuyente = entrar_al_panel();
        $user = $contribuyente->users()->first() ?? auth()->user();
        $token = auth()->user()->createToken('viejo');

        $this->delete(route('panel.tokens.destroy', $token->accessToken->id))
            ->assertRedirect(route('panel.tokens'));

        expect(auth()->user()->tokens()->count())->toBe(0);
    });
});

describe('configuración', function () {
    it('actualiza los datos del contribuyente', function () {
        $contribuyente = entrar_al_panel();

        $this->put(route('panel.configuracion.update'), [
            'razon_social' => 'Razón Nueva S.A.',
            'nombre_comercial' => 'La Nueva',
            'dir_matriz' => 'Av. Siempre Viva 123',
        ])->assertRedirect(route('panel.configuracion'));

        expect($contribuyente->refresh()->razon_social)->toBe('Razón Nueva S.A.');
    });

    // ficha 2.34, Anexo 21: designaciones que salen como leyenda en cada comprobante
    it('guarda las designaciones del SRI y las muestra en el formulario', function () {
        $contribuyente = entrar_al_panel();

        $this->put(route('panel.configuracion.update'), [
            'razon_social' => 'Razón Nueva S.A.',
            'agente_retencion_resolucion' => '0006498',
            'contribuyente_especial_resolucion' => '5368',
            'regimen_rimpe' => 'rimpe',
            'gran_contribuyente_resolucion' => 'NAC-GCFOIOC21-00000868-E',
        ])->assertRedirect(route('panel.configuracion'));

        expect($contribuyente->refresh()->agente_retencion_resolucion)->toBe('6498')
            ->and($contribuyente->contribuyente_especial_resolucion)->toBe('5368')
            ->and($contribuyente->regimen_rimpe)->toBe(RegimenRimpe::Rimpe)
            ->and($contribuyente->gran_contribuyente_resolucion)->toBe('NAC-GCFOIOC21-00000868-E');

        $this->get(route('panel.configuracion'))->assertInertia(
            fn (Assert $page) => $page
                ->where('contribuyente.agente_retencion_resolucion', '6498')
                ->where('contribuyente.contribuyente_especial_resolucion', '5368')
                ->where('contribuyente.regimen_rimpe', 'rimpe')
                ->where('contribuyente.gran_contribuyente_resolucion', 'NAC-GCFOIOC21-00000868-E')
                ->has('regimenes_rimpe', 2),
        );

        // el select manda cadena vacía para "no aplica"
        $this->put(route('panel.configuracion.update'), [
            'razon_social' => 'Razón Nueva S.A.',
            'regimen_rimpe' => '',
        ])->assertRedirect(route('panel.configuracion'));

        expect($contribuyente->refresh()->regimen_rimpe)->toBeNull();
    });

    it('rechaza una resolución de agente de retención con formato inválido', function () {
        entrar_al_panel();

        $this->from(route('panel.configuracion'))
            ->put(route('panel.configuracion.update'), [
                'razon_social' => 'Razón Nueva S.A.',
                'agente_retencion_resolucion' => 'NAC-6498',
            ])->assertRedirect(route('panel.configuracion'))
            ->assertSessionHasErrors('agente_retencion_resolucion');
    });

    it('sube el certificado .p12 desde el panel y muestra sus metadatos', function () {
        $contribuyente = entrar_al_panel(); // factory ya trae certificado; lo reemplazamos
        $archivo = UploadedFile::fake()->createWithContent('firma.p12', p12_de_prueba());

        $this->put(route('panel.configuracion.certificado'), [
            'certificado' => $archivo,
            'clave' => 'clave-prueba',
        ])->assertRedirect(route('panel.configuracion'));

        $contribuyente->refresh();
        expect($contribuyente->certificado_p12)->toBe(base64_encode(p12_de_prueba()))
            ->and($contribuyente->certificado_titular)->toBe('CERTIFICADO DE PRUEBA');

        $this->get(route('panel.configuracion'))->assertInertia(
            fn (Assert $page) => $page
                ->where('certificado.titular', 'CERTIFICADO DE PRUEBA')
                ->where('certificado.vencido', false),
        );
    });

    it('rechaza desde el panel un certificado con clave incorrecta', function () {
        entrar_al_panel();
        $archivo = UploadedFile::fake()->createWithContent('firma.p12', p12_de_prueba());

        $this->put(route('panel.configuracion.certificado'), [
            'certificado' => $archivo,
            'clave' => 'clave-equivocada',
        ])->assertInvalid(['certificado' => 'La clave del certificado no es correcta.']);
    });

    it('sube el logo del RIDE y lo sirve como vista previa', function () {
        $contribuyente = entrar_al_panel();

        // el recortador del panel envía el PNG encuadrado como data-uri
        $this->post(route('panel.configuracion.logo'), [
            'logo' => 'data:image/png;base64,'.base64_encode(imagen_de_prueba(600, 300)),
        ])->assertRedirect(route('panel.configuracion'));

        $contribuyente->refresh();
        expect($contribuyente->logo_path)->not->toBeNull();
        Storage::assertExists($contribuyente->logo_path);

        // la página expone la URL y la ruta sirve la imagen
        $this->get(route('panel.configuracion'))->assertInertia(
            fn (Assert $page) => $page->whereNot('logo_url', null),
        );
        $this->get(route('panel.configuracion.logo.mostrar'))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'image/png');
    });

    it('rechaza desde el panel un logo que no es una imagen', function () {
        entrar_al_panel();

        $this->post(route('panel.configuracion.logo'), [
            'logo' => base64_encode('no soy una imagen'),
        ])->assertInvalid(['logo' => 'El logo debe ser una imagen PNG, JPEG o WebP.']);
    });

    it('quita el logo desde el panel', function () {
        $contribuyente = entrar_al_panel();
        $contribuyente->guardarLogo(LogoRide::desdeImagen(imagen_de_prueba()));
        $ruta = (string) $contribuyente->logo_path;

        $this->delete(route('panel.configuracion.logo.quitar'))
            ->assertRedirect(route('panel.configuracion'));

        expect($contribuyente->refresh()->logo_path)->toBeNull();
        Storage::assertMissing($ruta);
    });

    it('la vista previa del logo responde 404 si no hay logo', function () {
        entrar_al_panel();

        $this->get(route('panel.configuracion.logo.mostrar'))->assertNotFound();
    });

    it('el estado del comprobante queda etiquetado en la página', function () {
        $contribuyente = entrar_al_panel();

        $this->get(route('panel.configuracion'))->assertInertia(
            fn (Assert $page) => $page
                ->component('Panel/Configuracion')
                ->where('contribuyente.tiene_certificado', true)
                ->where('contribuyente.ruc', $contribuyente->ruc),
        );
    });
});

describe('anulación', function () {
    beforeEach(function () {
        $this->gateway = new FakeSriGateway;
        $this->app->instance(SriGateway::class, $this->gateway);
        Queue::fake();
    });

    it('el listado indica el estado de la anulación y si se puede pedir', function () {
        $contribuyente = entrar_al_panel();
        Comprobante::factory()->autorizado()->create(['contribuyente_id' => $contribuyente->id]);
        Comprobante::factory()->conAnulacion(EstadoAnulacion::PendienteDeAnular)->create(['contribuyente_id' => $contribuyente->id]);
        Comprobante::factory()->create(['contribuyente_id' => $contribuyente->id]);

        $this->get(route('panel.comprobantes'))->assertInertia(
            fn (Assert $page) => $page
                // los más recientes primero
                ->where('comprobantes.data.0.anulacion', null)
                ->where('comprobantes.data.0.anulable', false)
                ->where('comprobantes.data.1.anulacion', 'pendiente_de_anular')
                ->where('comprobantes.data.1.anulable', false)
                ->where('comprobantes.data.2.anulacion', null)
                ->where('comprobantes.data.2.anulable', true),
        );
    });

    it('anular desde el panel usa el mismo caso de uso que la API y notifica al integrador', function () {
        $contribuyente = entrar_al_panel();
        WebhookEndpoint::factory()->deContribuyente($contribuyente)->create();
        $comprobante = Comprobante::factory()->autorizado()->create(['contribuyente_id' => $contribuyente->id]);

        $this->from(route('panel.comprobantes'))
            ->post(route('panel.comprobantes.anular', $comprobante))
            ->assertRedirect(route('panel.comprobantes'))
            ->assertSessionHas('exito', fn (string $mensaje): bool => str_contains($mensaje, 'SRI en Línea'));

        expect($comprobante->refresh()->anulacion)->toBe(EstadoAnulacion::Solicitada)
            ->and($this->gateway->consultasDeValidez)->toBe([$comprobante->clave_acceso])
            ->and(WebhookEntrega::sole()->evento)->toBe('comprobante.anulacion_solicitada');
    });

    it('avisa en el acto si el SRI ya lo reporta anulado', function () {
        $contribuyente = entrar_al_panel();
        $comprobante = Comprobante::factory()->autorizado()->create(['contribuyente_id' => $contribuyente->id]);
        $this->gateway->responderValidez($comprobante->clave_acceso, 'ANULADO');

        $this->from(route('panel.comprobantes'))
            ->post(route('panel.comprobantes.anular', $comprobante))
            ->assertSessionHas('exito', "Comprobante {$comprobante->secuencial} anulado en el SRI.");
    });

    it('muestra el motivo si la normativa no permite anularlo', function () {
        $contribuyente = entrar_al_panel();
        $comprobante = Comprobante::factory()->autorizado()->create([
            'contribuyente_id' => $contribuyente->id,
            'emitido_en' => now()->subMonths(3)->toDateString(),
        ]);

        $this->from(route('panel.comprobantes'))
            ->post(route('panel.comprobantes.anular', $comprobante))
            ->assertRedirect(route('panel.comprobantes'))
            ->assertSessionHasErrors('anulacion');

        expect(session('errors')->first('anulacion'))->toContain('Emita una nota de crédito')
            ->and($comprobante->refresh()->anulacion)->toBeNull();
    });

    it('no anula comprobantes ajenos', function () {
        $ajeno = Comprobante::factory()->autorizado()->create();
        entrar_al_panel();

        $this->post(route('panel.comprobantes.anular', $ajeno))->assertNotFound();

        expect($ajeno->refresh()->anulacion)->toBeNull();
    });
});
