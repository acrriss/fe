<?php

use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\CuotaPorAgotarse;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Cuota\AvisarConsumoDeCuota;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Support\Facades\Notification;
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

it('no avisa a contribuyentes sin plan ni a los gestionados por un partner', function () {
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
