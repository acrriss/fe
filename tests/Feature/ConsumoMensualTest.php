<?php

use App\Models\Comprobante;
use App\Models\ConsumoMensual;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\Plan;
use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/*
 * La cuota mensual se lee de un contador (ConsumoMensual), no de un
 * COUNT(*) sobre `comprobantes` en cada emisión: a fin de mes, un
 * contribuyente grande tiene ~2M filas en el mes.
 */

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, new FakeXmlSigner);
    config()->set('sri.autorizacion.espera_ms', 0);
    Storage::fake();
});

describe('el contador', function () {
    it('cada emisión suma al consumo del mes, con cualquier desenlace', function () {
        $contribuyente = actuar_como_contribuyente();

        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))->assertSuccessful();
        $this->gateway->devolverComprobantes();
        $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))->assertUnprocessable();

        expect($contribuyente->emisionesDelMes())->toBe(2)
            ->and(ConsumoMensual::sole()->emisiones)->toBe(2);
    });

    it('el reintento reutiliza el registro y no consume cuota', function () {
        $contribuyente = actuar_como_contribuyente();
        $this->gateway->devolverComprobantes();
        $emision = $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'));
        $this->gateway->autorizarDeNuevo();

        $this->postJson(route('api.v1.comprobantes.reintentar', $emision->json('id')), payload_emision('factura'))
            ->assertSuccessful();

        expect($contribuyente->emisionesDelMes())->toBe(1);
    });

    it('cada mes calendario lleva su propio consumo', function () {
        $contribuyente = Contribuyente::factory()->create();
        $this->travelTo(now()->setDate(2026, 9, 30)->setTime(23, 59));
        Comprobante::factory()->count(2)->create(['contribuyente_id' => $contribuyente->id]);

        $this->travelTo(now()->setDate(2026, 10, 1)->setTime(0, 1));
        Comprobante::factory()->create(['contribuyente_id' => $contribuyente->id]);

        expect($contribuyente->emisionesDelMes())->toBe(1)
            ->and(ConsumoMensual::delContribuyente($contribuyente, now()->subMonth()))->toBe(2);
    });

    it('el pool del partner suma solo a sus contribuyentes gestionados', function () {
        $partner = Partner::factory()->create();
        [$uno, $otro] = Contribuyente::factory()->count(2)->create(['partner_id' => $partner->id]);
        $ajeno = Contribuyente::factory()->create();

        Comprobante::factory()->count(2)->create(['contribuyente_id' => $uno->id]);
        Comprobante::factory()->create(['contribuyente_id' => $otro->id]);
        Comprobante::factory()->count(5)->create(['contribuyente_id' => $ajeno->id]);

        expect($partner->emisionesDelMes())->toBe(3);
    });

    it('sin emisiones en el mes el consumo es cero', function () {
        expect(Contribuyente::factory()->create()->emisionesDelMes())->toBe(0);
    });
});

it('la emisión verifica la cuota sin contar filas de comprobantes', function () {
    $plan = Plan::factory()->conCuota(100)->create();
    actuar_como_contribuyente(atributos: ['plan_id' => $plan->id]);

    $conteos = [];
    DB::listen(function (QueryExecuted $consulta) use (&$conteos): void {
        if (preg_match('/count\(\*\).*from\s+"?comprobantes"?/i', $consulta->sql)) {
            $conteos[] = $consulta->sql;
        }
    });

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))->assertSuccessful();

    expect($conteos)->toBe([]);
});

it('la cuota se agota con el contador', function () {
    $plan = Plan::factory()->conCuota(2)->create();
    $contribuyente = actuar_como_contribuyente(atributos: ['plan_id' => $plan->id]);
    ConsumoMensual::query()->create([
        'contribuyente_id' => $contribuyente->id,
        'periodo' => now()->startOfMonth()->toDateString(),
        'emisiones' => 2,
    ]);

    $this->postJson(route('api.v1.comprobantes.emitir'), payload_emision('factura'))
        ->assertTooManyRequests();

    expect(Comprobante::count())->toBe(0);
});

it('la migración rellena el consumo con lo ya emitido', function () {
    $contribuyente = Contribuyente::factory()->create();
    $this->travelTo(now()->setDate(2026, 9, 15));
    Comprobante::factory()->count(2)->create(['contribuyente_id' => $contribuyente->id]);
    $this->travelTo(now()->setDate(2026, 10, 15));
    Comprobante::factory()->count(3)->create([
        'contribuyente_id' => $contribuyente->id,
        'estado' => EstadoComprobante::Autorizado,
    ]);

    $migracion = require database_path('migrations/2026_10_30_123655_create_consumos_mensuales_table.php');
    Schema::drop('consumos_mensuales');
    $migracion->up();

    expect($contribuyente->emisionesDelMes())->toBe(3)
        ->and(ConsumoMensual::delContribuyente($contribuyente, now()->subMonth()))->toBe(2);
});
