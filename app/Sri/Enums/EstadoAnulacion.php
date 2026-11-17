<?php

namespace App\Sri\Enums;

/**
 * Ciclo de vida de la anulación de un comprobante autorizado (columna
 * `anulacion` de `comprobantes`; null = nadie pidió anularlo).
 *
 * El SRI no expone un servicio para anular: el emisor lo hace en SRI en
 * Línea (Res. NAC-DGERCGC25-00000014, Art. 2) y fe concilia el resultado
 * con la consulta de validez (§8).
 *
 *  - solicitada: el integrador avisó que lo anulará; el SRI aún lo ve AUTORIZADO.
 *  - pendiente_de_anular: el SRI espera la aceptación del receptor
 *    (solo retenciones, notas de crédito y de débito, Art. 4).
 *  - anulado: el SRI lo reporta ANULADO.
 *  - sin_efecto: el receptor rechazó la anulación o no respondió en 5 días
 *    hábiles; el comprobante sigue válido (Art. 4).
 *  - vencida: pasó el plazo sin que el SRI registrara la anulación (Art. 3).
 */
enum EstadoAnulacion: string
{
    case Solicitada = 'solicitada';
    case PendienteDeAnular = 'pendiente_de_anular';
    case Anulado = 'anulado';
    case SinEfecto = 'sin_efecto';
    case Vencida = 'vencida';

    /**
     * Si es verdadero, el job de conciliación sigue consultando al SRI.
     */
    public function enCurso(): bool
    {
        return $this === self::Solicitada || $this === self::PendienteDeAnular;
    }
}
