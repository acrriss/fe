<?php

namespace App\Sri\Anulacion;

use App\Sri\Enums\TipoComprobante;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Plazos de anulación de comprobantes electrónicos según la Res.
 * NAC-DGERCGC25-00000014, reformada por la NAC-DGERCGC25-00000017.
 *
 * Solo se descuentan los fines de semana. Los feriados (nacionales o
 * locales) no se calculan: el margen de conciliación los absorbe. Queda
 * fuera la excepción del Art. 3 para las retenciones del Art. 26 del
 * Reglamento del ISD, que no tienen plazo.
 */
final class PlazoAnulacion
{
    /**
     * Último día para anular en línea: el día 7 del mes siguiente al de
     * emisión, o el siguiente día hábil si cae en fin de semana (Art. 3).
     */
    public static function limiteEnLinea(CarbonInterface $emitidoEn): CarbonImmutable
    {
        $limite = CarbonImmutable::instance($emitidoEn)
            ->startOfMonth()
            ->addMonthNoOverflow()
            ->setDay(7);

        while ($limite->isWeekend()) {
            $limite = $limite->addDay();
        }

        return $limite->endOfDay();
    }

    /**
     * Hasta cuándo fe acepta que se le avise una anulación: el límite en
     * línea más el margen configurado. Es permisivo a propósito, porque
     * los feriados no se calculan y un día 7 feriado corre el plazo. Si
     * ya no procede, el SRI no la registra y la conciliación la da por
     * vencida.
     */
    public static function limiteParaSolicitar(CarbonInterface $emitidoEn): CarbonImmutable
    {
        return self::limiteEnLinea($emitidoEn)
            ->addWeekdays(config()->integer('sri.anulacion.margen_dias_habiles'))
            ->endOfDay();
    }

    /**
     * Hasta cuándo puede el SRI reflejar la anulación: el límite en línea,
     * más los 5 días hábiles que tiene el receptor para aceptarla cuando
     * el tipo lo exige (Art. 4), más el margen configurado. Pasado este
     * momento, la conciliación deja de consultar y da la anulación por
     * resuelta.
     */
    public static function finDeConciliacion(TipoComprobante $tipo, CarbonInterface $emitidoEn): CarbonImmutable
    {
        $diasHabiles = config()->integer('sri.anulacion.margen_dias_habiles')
            + ($tipo->anulacionRequiereAceptacion() ? 5 : 0);

        return self::limiteEnLinea($emitidoEn)->addWeekdays($diasHabiles)->endOfDay();
    }
}
