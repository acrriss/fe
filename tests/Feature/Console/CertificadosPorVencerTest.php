<?php

use App\Jobs\EnviarWebhookJob;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Notifications\CertificadoPorVencer;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('publica certificado.por_vencer en los umbrales configurados', function () {
    $contribuyente = Contribuyente::factory()
        ->conCertificado()
        ->create(['certificado_valido_hasta' => today()->addDays(7)->setTime(14, 30)]);
    WebhookEndpoint::factory()->deContribuyente($contribuyente)->create();

    $this->artisan('webhooks:certificados-por-vencer')
        ->expectsOutputToContain('notificados: 1')
        ->assertSuccessful();

    Queue::assertPushed(EnviarWebhookJob::class, 1);

    $entrega = WebhookEntrega::first();
    expect($entrega->evento)->toBe('certificado.por_vencer')
        ->and($entrega->payload['datos']['diasRestantes'])->toBe(7)
        ->and($entrega->payload['contribuyente']['id'])->toBe($contribuyente->uuid);
});

it('no notifica certificados fuera de los umbrales', function () {
    $contribuyente = Contribuyente::factory()
        ->conCertificado()
        ->create(['certificado_valido_hasta' => today()->addDays(20)]);
    WebhookEndpoint::factory()->deContribuyente($contribuyente)->create();

    $this->artisan('webhooks:certificados-por-vencer')
        ->expectsOutputToContain('notificados: 0')
        ->assertSuccessful();

    expect(WebhookEntrega::count())->toBe(0);
});

it('el evento indica si fe avisó por correo a los usuarios del contribuyente', function () {
    $partner = Partner::factory()->create();
    WebhookEndpoint::factory()->dePartner($partner)->create();
    $conUsuarios = contribuyente_gestionado($partner, ['certificado_valido_hasta' => today()->addDays(7)]);
    User::factory()->create(['contribuyente_id' => $conUsuarios->id]);
    $aprovisionado = Contribuyente::factory()->conCertificado()->create([
        'partner_id' => $partner->id,
        'certificado_valido_hasta' => today()->addDays(7),
    ]);

    $this->artisan('webhooks:certificados-por-vencer')->assertSuccessful();

    $notificadoPorCorreo = fn (Contribuyente $contribuyente): bool => WebhookEntrega::all()
        ->sole(fn (WebhookEntrega $entrega): bool => $entrega->payload['contribuyente']['id'] === $contribuyente->uuid)
        ->payload['datos']['notificadoPorCorreo'];

    expect($notificadoPorCorreo($conUsuarios))->toBeTrue()
        ->and($notificadoPorCorreo($aprovisionado))->toBeFalse();
});

it('el partner del contribuyente también recibe el aviso', function () {
    $partner = Partner::factory()->create();
    $contribuyente = contribuyente_gestionado($partner, [
        'certificado_valido_hasta' => today()->addDays(30),
    ]);
    WebhookEndpoint::factory()->dePartner($partner)->create();

    $this->artisan('webhooks:certificados-por-vencer')->assertSuccessful();

    expect(WebhookEntrega::count())->toBe(1);
});

describe('aviso a los usuarios del contribuyente', function () {
    it('notifica por campana y correo a todos sus usuarios', function () {
        Notification::fake();
        $contribuyente = Contribuyente::factory()
            ->conCertificado()
            ->create(['certificado_valido_hasta' => today()->addDays(7)->setTime(14, 30)]);
        $usuarios = User::factory()->count(2)->create(['contribuyente_id' => $contribuyente->id]);
        $ajeno = User::factory()->create();

        $this->artisan('webhooks:certificados-por-vencer')->assertSuccessful();

        Notification::assertSentTo(
            $usuarios,
            CertificadoPorVencer::class,
            fn (CertificadoPorVencer $aviso, array $canales): bool => $aviso->diasRestantes === 7
                && $canales === ['database', 'mail'],
        );
        Notification::assertNotSentTo($ajeno, CertificadoPorVencer::class);
    });

    it('no notifica fuera de los umbrales', function () {
        Notification::fake();
        $contribuyente = Contribuyente::factory()
            ->conCertificado()
            ->create(['certificado_valido_hasta' => today()->addDays(20)]);
        User::factory()->create(['contribuyente_id' => $contribuyente->id]);

        $this->artisan('webhooks:certificados-por-vencer')->assertSuccessful();

        Notification::assertNothingSent();
    });

    it('el aviso dice cuándo vence y lleva a Configuración', function (int $dias, string $cuando) {
        // la notificación va en cola: solo se simulan los envíos de webhook
        Queue::fake([EnviarWebhookJob::class]);
        $contribuyente = Contribuyente::factory()
            ->conCertificado()
            ->create(['certificado_valido_hasta' => today()->addDays($dias)]);
        $usuario = User::factory()->create(['contribuyente_id' => $contribuyente->id]);

        $this->artisan('webhooks:certificados-por-vencer')->assertSuccessful();

        $notificacion = $usuario->notifications()->sole()->paraPanel();
        expect($notificacion['titulo'])->toBe('Certificado de firma por vencer')
            ->and($notificacion['mensaje'])->toStartWith("Tu certificado de firma {$cuando} (")
            ->and($notificacion['url'])->toBe('/panel/configuracion');
    })->with([
        '30 días' => [30, 'vence en 30 días'],
        'mañana' => [1, 'vence mañana'],
    ]);

    it('el correo indica la fecha de vencimiento', function () {
        $usuario = User::factory()->create();
        $correo = (new CertificadoPorVencer(7, today()->addDays(7)))->toMail($usuario);

        expect($correo->subject)->toBe('Tu certificado de firma vence en 7 días')
            ->and((string) $correo->render())->toContain(today()->addDays(7)->format('d/m/Y'))
            ->toContain(route('panel.configuracion'));
    });
});
