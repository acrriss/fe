<?php

use App\Jobs\EnviarWebhookJob;
use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\Plan;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEntrega;
use App\Notifications\CuotaDelPartnerPorAgotarse;
use App\Notifications\CuotaPorAgotarse;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Cuota\AvisarConsumoDeCuota;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Contribuyente directo con un plan de 10 comprobantes, uno de sus
 * usuarios y `$emitidos` comprobantes ya registrados este mes.
 *
 * @return array{0: Contribuyente, 1: User}
 */
function contribuyente_con_consumo(int $emitidos, int $cuota = 10): array
{
    $contribuyente = Contribuyente::factory()->create([
        'plan_id' => Plan::factory()->conCuota($cuota)->create(['nombre' => 'Emprendedor'])->id,
    ]);
    $usuario = User::factory()->create(['contribuyente_id' => $contribuyente->id]);
    Comprobante::factory()->count($emitidos)->create(['contribuyente_id' => $contribuyente->id]);

    return [$contribuyente, $usuario];
}

/**
 * Partner con cuota pool de 10 y dos gestionados que ya emitieron
 * `$porCadaUno` comprobantes cada uno este mes.
 *
 * @return array{0: Partner, 1: Contribuyente}
 */
function partner_con_consumo(int $porCadaUno, ?int $cuota = 10): array
{
    $partner = Partner::factory()->create(['cuota_mensual' => $cuota]);
    $gestionados = Contribuyente::factory()->count(2)->create(['partner_id' => $partner->id]);

    foreach ($gestionados as $gestionado) {
        Comprobante::factory()->count($porCadaUno)->create(['contribuyente_id' => $gestionado->id]);
    }

    return [$partner, $gestionados->first()];
}

beforeEach(function () {
    Notification::fake();
});

it('avisa al llegar al 80 % de la cuota', function () {
    [$contribuyente, $usuario] = contribuyente_con_consumo(8);

    app(AvisarConsumoDeCuota::class)($contribuyente);

    Notification::assertSentTo(
        $usuario,
        CuotaPorAgotarse::class,
        fn (CuotaPorAgotarse $aviso, array $canales): bool => $aviso->umbral === 80
            && $aviso->emisiones === 8
            && $canales === ['database', 'mail'],
    );
});

it('no avisa por debajo del primer umbral', function () {
    [$contribuyente] = contribuyente_con_consumo(7);

    app(AvisarConsumoDeCuota::class)($contribuyente);

    Notification::assertNothingSent();
});

it('avisa cada umbral una sola vez por mes', function () {
    [$contribuyente, $usuario] = contribuyente_con_consumo(8);
    $avisar = app(AvisarConsumoDeCuota::class);

    $avisar($contribuyente);
    Comprobante::factory()->create(['contribuyente_id' => $contribuyente->id]); // 9: sigue en 80 %
    $avisar($contribuyente);
    Comprobante::factory()->create(['contribuyente_id' => $contribuyente->id]); // 10: 100 %
    $avisar($contribuyente);
    $avisar($contribuyente);

    Notification::assertSentToTimes($usuario, CuotaPorAgotarse::class, 2);
    Notification::assertSentTo($usuario, CuotaPorAgotarse::class, fn (CuotaPorAgotarse $aviso): bool => $aviso->umbral === 100);
});

it('si salta directo al 100 % avisa solo ese umbral', function () {
    [$contribuyente, $usuario] = contribuyente_con_consumo(3, cuota: 3);

    app(AvisarConsumoDeCuota::class)($contribuyente);

    Notification::assertSentToTimes($usuario, CuotaPorAgotarse::class, 1);
    Notification::assertSentTo($usuario, CuotaPorAgotarse::class, fn (CuotaPorAgotarse $aviso): bool => $aviso->umbral === 100);
});

it('al mes siguiente vuelve a avisar', function () {
    [$contribuyente, $usuario] = contribuyente_con_consumo(8);
    $contribuyente->update(['cuota_avisada_periodo' => now()->subMonthNoOverflow()->format('Y-m'), 'cuota_avisada_umbral' => 100]);

    app(AvisarConsumoDeCuota::class)($contribuyente);

    Notification::assertSentTo($usuario, CuotaPorAgotarse::class, fn (CuotaPorAgotarse $aviso): bool => $aviso->umbral === 80);
});

it('no avisa a los usuarios de contribuyentes sin plan ni de gestionados por un partner', function () {
    $sinPlan = Contribuyente::factory()->create();
    User::factory()->create(['contribuyente_id' => $sinPlan->id]);
    Comprobante::factory()->count(5)->create(['contribuyente_id' => $sinPlan->id]);

    [$gestionado] = contribuyente_con_consumo(8);
    $gestionado->update(['partner_id' => Partner::factory()->create()->id]);

    app(AvisarConsumoDeCuota::class)($sinPlan);
    app(AvisarConsumoDeCuota::class)($gestionado->refresh());

    Notification::assertNothingSent();
});

it('el aviso explica el consumo y, al agotarse, desde cuándo podrá emitir', function () {
    $usuario = User::factory()->create();

    $al80 = (new CuotaPorAgotarse(80, 8, 10, 'Emprendedor'))->toArray($usuario);
    $agotada = (new CuotaPorAgotarse(100, 10, 10, 'Emprendedor'))->toArray($usuario);

    expect($al80['titulo'])->toBe('Usaste el 80 % de tu cuota mensual')
        ->and($al80['mensaje'])->toBe('Llevas 8 de 10 comprobantes del plan Emprendedor este mes')
        ->and($al80['url'])->toBe('/panel')
        ->and($agotada['titulo'])->toBe('Cuota mensual agotada')
        ->and($agotada['mensaje'])->toBe('Usaste los 10 comprobantes del plan Emprendedor de este mes: no podrás emitir hasta el '
            .now()->addMonthNoOverflow()->startOfMonth()->format('d/m/Y'));

    $correo = (new CuotaPorAgotarse(100, 10, 10, 'Emprendedor'))->toMail($usuario);
    expect($correo->subject)->toBe('Cuota mensual agotada')
        ->and((string) $correo->render())->toContain('cambia a un plan con más comprobantes')
        ->toContain(route('panel.inicio'));
});

it('la emisión que agota la cuota dispara el aviso', function () {
    $this->app->instance(SriGateway::class, new FakeSriGateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();

    $plan = Plan::factory()->conCuota(1)->create();
    $contribuyente = actuar_como_contribuyente(atributos: ['plan_id' => $plan->id]);
    $usuario = $contribuyente->users()->sole();

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))->assertSuccessful();

    Notification::assertSentTo($usuario, CuotaPorAgotarse::class, fn (CuotaPorAgotarse $aviso): bool => $aviso->umbral === 100);
});

describe('cuota pool del partner', function () {
    beforeEach(function () {
        Queue::fake([EnviarWebhookJob::class]);
    });

    it('avisa al partner (y no a los usuarios del gestionado) al llegar al 80 % del pool', function () {
        [$partner, $gestionado] = partner_con_consumo(4);
        $usuario = User::factory()->create(['contribuyente_id' => $gestionado->id]);

        app(AvisarConsumoDeCuota::class)($gestionado);

        Notification::assertSentTo(
            $partner,
            CuotaDelPartnerPorAgotarse::class,
            fn (CuotaDelPartnerPorAgotarse $aviso, array $canales): bool => $aviso->umbral === 80
                && $aviso->emisiones === 8
                && $canales === ['database', 'mail'],
        );
        Notification::assertNotSentTo($usuario, CuotaPorAgotarse::class);
    });

    it('publica cuota.por_agotarse solo a los endpoints del partner, sin contribuyente', function () {
        [$partner, $gestionado] = partner_con_consumo(5);
        $delPartner = WebhookEndpoint::factory()->dePartner($partner)->create();
        WebhookEndpoint::factory()->deContribuyente($gestionado)->create();

        app(AvisarConsumoDeCuota::class)($gestionado);

        $entrega = WebhookEntrega::sole();
        expect($entrega->webhook_endpoint_id)->toBe($delPartner->id)
            ->and($entrega->evento)->toBe('cuota.por_agotarse')
            ->and($entrega->payload['contribuyente'])->toBeNull()
            ->and($entrega->payload['datos'])->toBe([
                'umbral' => 100,
                'emisionesDelMes' => 10,
                'cuotaMensual' => 10,
                'periodo' => now()->format('Y-m'),
                'renuevaEl' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            ]);
    });

    it('avisa cada umbral del pool una sola vez por mes', function () {
        [$partner, $gestionado] = partner_con_consumo(4);
        WebhookEndpoint::factory()->dePartner($partner)->create();
        $avisar = app(AvisarConsumoDeCuota::class);

        $avisar($gestionado);
        $avisar($gestionado);

        Notification::assertSentToTimes($partner, CuotaDelPartnerPorAgotarse::class, 1);
        expect(WebhookEntrega::count())->toBe(1);
    });

    it('un partner sin cuota (ilimitado) no recibe avisos', function () {
        [$partner, $gestionado] = partner_con_consumo(50, cuota: null);
        WebhookEndpoint::factory()->dePartner($partner)->create();

        app(AvisarConsumoDeCuota::class)($gestionado);

        Notification::assertNothingSent();
        expect(WebhookEntrega::count())->toBe(0);
    });

    it('el aviso al partner aclara que la cuota es de todos sus contribuyentes', function () {
        $partner = Partner::factory()->create();

        $al80 = (new CuotaDelPartnerPorAgotarse(80, 800, 1000))->toArray($partner);
        $agotada = (new CuotaDelPartnerPorAgotarse(100, 1000, 1000))->toArray($partner);

        expect($al80['mensaje'])->toBe('Tus contribuyentes llevan 800 de 1000 comprobantes este mes')
            ->and($al80['url'])->toBe('/partner')
            ->and($agotada['titulo'])->toBe('Cuota mensual agotada')
            ->and($agotada['mensaje'])->toStartWith('Tus contribuyentes usaron los 1000 comprobantes de este mes: ninguno podrá emitir hasta el');

        $correo = (new CuotaDelPartnerPorAgotarse(100, 1000, 1000))->toMail($partner);
        expect((string) $correo->render())->toContain('La cuota es compartida')
            ->toContain(route('partner.inicio'));
    });

    it('la emisión on-behalf que agota el pool avisa al partner', function () {
        $this->app->instance(SriGateway::class, new FakeSriGateway);
        $this->app->instance(XmlSigner::class, new FakeXmlSigner);
        config()->set('sri.autorizacion.espera_ms', 0);
        Storage::fake();

        $partner = actuar_como_partner(['cuota_mensual' => 1]);
        $gestionado = contribuyente_gestionado($partner);

        $this->postJson(
            route('api.v1.comprobantes.emitir'),
            payload_emision('factura'),
            ['X-Contribuyente' => $gestionado->uuid],
        )->assertSuccessful();

        Notification::assertSentTo($partner, CuotaDelPartnerPorAgotarse::class, fn (CuotaDelPartnerPorAgotarse $aviso): bool => $aviso->umbral === 100);
    });
});
