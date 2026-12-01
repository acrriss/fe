<?php

use App\Sri\Anulacion\PlazoAnulacion;
use App\Sri\Enums\TipoComprobante;
use Carbon\CarbonImmutable;

/*
 * Res. NAC-DGERCGC25-00000014 reformada por la NAC-DGERCGC25-00000017:
 * anulación en línea hasta el día 7 del mes siguiente (Art. 3) y 5 días
 * hábiles de aceptación del receptor en retenciones y notas (Art. 4).
 */

describe('límite en línea (Art. 3)', function () {
    it('vence el día 7 del mes siguiente al de emisión, al final del día', function () {
        $limite = PlazoAnulacion::limiteEnLinea(CarbonImmutable::parse('2026-11-17'));

        expect($limite->toDateTimeString())->toBe('2026-12-07 23:59:59');
    });

    it('se corre al siguiente día hábil si el día 7 cae en fin de semana', function () {
        // 2026-11-07 es sábado
        expect(PlazoAnulacion::limiteEnLinea(CarbonImmutable::parse('2026-10-31'))->toDateString())
            ->toBe('2026-11-09');
    });

    it('cruza el año y no se desborda en meses cortos', function (string $emision, string $limite) {
        expect(PlazoAnulacion::limiteEnLinea(CarbonImmutable::parse($emision))->toDateString())->toBe($limite);
    })->with([
        'diciembre' => ['2026-12-31', '2027-01-07'],
        'enero 31 (febrero corto; el 7 es domingo)' => ['2027-01-31', '2027-02-08'],
    ]);
});

describe('fin de la conciliación', function () {
    beforeEach(fn () => config()->set('sri.anulacion.margen_dias_habiles', 2));

    it('en una factura suma solo el margen: no requiere aceptación', function () {
        $fin = PlazoAnulacion::finDeConciliacion(TipoComprobante::Factura, CarbonImmutable::parse('2026-11-17'));

        expect($fin->toDateTimeString())->toBe('2026-12-09 23:59:59');
    });

    it('en retenciones y notas suma además los 5 días hábiles de aceptación (Art. 4)', function (TipoComprobante $tipo) {
        $fin = PlazoAnulacion::finDeConciliacion($tipo, CarbonImmutable::parse('2026-11-17'));

        // lunes 7 + 7 días hábiles = miércoles 16
        expect($fin->toDateString())->toBe('2026-12-16');
    })->with([TipoComprobante::NotaCredito, TipoComprobante::NotaDebito, TipoComprobante::ComprobanteRetencion]);
});
