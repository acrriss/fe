<?php

use App\Jobs\EnviarWebhookJob;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\User;
use App\Models\Vinculacion;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Notifications\VinculacionResuelta;
use App\Sri\Enums\EstadoVinculacion;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Dueño de cuenta directa autenticado por sesión web (no Sanctum).
 */
function dueno_de_cuenta(): array
{
    $contribuyente = Contribuyente::factory()->conCertificado()->create();
    $user = User::factory()->create(['contribuyente_id' => $contribuyente->id]);
    test()->actingAs($user);

    return [$contribuyente, $user];
}

it('muestra las solicitudes pendientes en Configuración', function () {
    [$contribuyente] = dueno_de_cuenta();
    $partner = Partner::factory()->create(['nombre' => 'POS Andino']);
    Vinculacion::factory()->create([
        'partner_id' => $partner->id,
        'contribuyente_id' => $contribuyente->id,
    ]);

    $this->get(route('panel.configuracion'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Panel/Configuracion')
            ->count('vinculaciones_pendientes', 1)
            ->where('vinculaciones_pendientes.0.partner', 'POS Andino'));
});

it('al aprobar, el contribuyente pasa a ser gestionado por el partner', function () {
    [$contribuyente] = dueno_de_cuenta();
    $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);

    $this->post(route('panel.vinculaciones.aprobar', $vinculacion->uuid))
        ->assertRedirect(route('panel.configuracion'));

    expect($vinculacion->refresh()->estado)->toBe(EstadoVinculacion::Aprobada)
        ->and($contribuyente->refresh()->partner_id)->toBe($vinculacion->partner_id);
});

it('al rechazar no cambia nada salvo el estado', function () {
    [$contribuyente] = dueno_de_cuenta();
    $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);

    $this->post(route('panel.vinculaciones.rechazar', $vinculacion->uuid))
        ->assertRedirect(route('panel.configuracion'));

    expect($vinculacion->refresh()->estado)->toBe(EstadoVinculacion::Rechazada)
        ->and($contribuyente->refresh()->partner_id)->toBeNull();
});

it('no puede resolver solicitudes de otros contribuyentes (404)', function () {
    dueno_de_cuenta();
    $ajena = Vinculacion::factory()->create(); // de otro contribuyente

    $this->post(route('panel.vinculaciones.aprobar', $ajena->uuid))->assertNotFound();

    expect($ajena->refresh()->estado)->toBe(EstadoVinculacion::Pendiente);
});

it('una solicitud ya resuelta responde 409', function () {
    [$contribuyente] = dueno_de_cuenta();
    $resuelta = Vinculacion::factory()->rechazada()->create(['contribuyente_id' => $contribuyente->id]);

    $this->post(route('panel.vinculaciones.aprobar', $resuelta->uuid))->assertStatus(409);
});

describe('aviso al partner al resolver la solicitud', function () {
    beforeEach(function () {
        Queue::fake([EnviarWebhookJob::class]);
    });

    it('al aprobar publica vinculacion.aprobada solo a los endpoints del partner', function () {
        [$contribuyente] = dueno_de_cuenta();
        $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);
        $delPartner = WebhookEndpoint::factory()->dePartner($vinculacion->partner)->create();
        WebhookEndpoint::factory()->deContribuyente($contribuyente)->create();
        WebhookEndpoint::factory()->dePartner(Partner::factory()->create())->create();

        $this->post(route('panel.vinculaciones.aprobar', $vinculacion->uuid));

        $entrega = WebhookEntrega::sole();
        expect($entrega->webhook_endpoint_id)->toBe($delPartner->id)
            ->and($entrega->evento)->toBe('vinculacion.aprobada')
            ->and($entrega->payload['contribuyente'])->toBe(['id' => $contribuyente->uuid, 'ruc' => $contribuyente->ruc])
            ->and($entrega->payload['datos']['id'])->toBe($vinculacion->uuid)
            ->and($entrega->payload['datos']['estado'])->toBe('aprobada')
            ->and($entrega->payload['datos']['contribuyente'])->toBe($contribuyente->uuid);
    });

    it('al rechazar publica vinculacion.rechazada sin el id del contribuyente', function () {
        [$contribuyente] = dueno_de_cuenta();
        $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);
        WebhookEndpoint::factory()->dePartner($vinculacion->partner)->create();

        $this->post(route('panel.vinculaciones.rechazar', $vinculacion->uuid));

        $entrega = WebhookEntrega::sole();
        expect($entrega->evento)->toBe('vinculacion.rechazada')
            ->and($entrega->payload['contribuyente'])->toBe(['id' => null, 'ruc' => $contribuyente->ruc])
            ->and($entrega->payload['datos']['estado'])->toBe('rechazada')
            ->and($entrega->payload['datos'])->not->toHaveKey('contribuyente');
    });

    it('notifica al partner en su panel y por correo', function (string $accion, string $estado) {
        Notification::fake();
        [$contribuyente] = dueno_de_cuenta();
        $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);

        $this->post(route("panel.vinculaciones.{$accion}", $vinculacion->uuid));

        Notification::assertSentTo(
            $vinculacion->partner,
            VinculacionResuelta::class,
            fn (VinculacionResuelta $aviso, array $canales): bool => $aviso->vinculacion->estado->value === $estado
                && $canales === ['database', 'mail'],
        );
    })->with([
        'aprobada' => ['aprobar', 'aprobada'],
        'rechazada' => ['rechazar', 'rechazada'],
    ]);

    it('el aviso al partner dice quién la resolvió y lleva a sus vinculaciones', function () {
        [$contribuyente] = dueno_de_cuenta();
        $contribuyente->update(['razon_social' => 'Comercial Andina S.A.']);
        $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $contribuyente->id]);

        $this->post(route('panel.vinculaciones.aprobar', $vinculacion->uuid));

        $aviso = $vinculacion->partner?->notifications()->sole()->paraPanel();
        expect($aviso['titulo'] ?? null)->toBe('Vinculación aprobada')
            ->and($aviso['mensaje'] ?? null)->toBe("Comercial Andina S.A. (RUC {$contribuyente->ruc}) aprobó tu solicitud: ya puedes emitir a su nombre")
            ->and($aviso['url'] ?? null)->toBe('/partner/vinculaciones');
    });

    it('el correo al partner explica el resultado', function () {
        $vinculacion = Vinculacion::factory()->rechazada()->create();
        $partner = $vinculacion->partner;

        $correo = (new VinculacionResuelta($vinculacion, 'Comercial Andina S.A.', '0992479248001'))->toMail($partner);

        expect($correo->subject)->toBe('Comercial Andina S.A. rechazó tu solicitud de vinculación')
            ->and((string) $correo->render())->toContain('volver a solicitarla')
            ->toContain(route('partner.vinculaciones'));
    });
});
