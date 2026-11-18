<?php

namespace App\Sri\Exceptions;

use DomainException;

/**
 * La normativa no admite la nota de crédito: el error se da antes de
 * firmarla y enviarla al SRI.
 */
final class NotaCreditoNoAdmitida extends DomainException
{
    public static function aConsumidorFinal(): self
    {
        return new self(
            'Una nota de crédito no se emite a consumidor final: identifique al comprador (tipoIdentificacionComprador distinto de 07). El SRI la rechaza con el error 69.',
        );
    }

    public static function sobreFacturaAConsumidorFinal(string $numDocModificado): self
    {
        return new self(
            "La factura {$numDocModificado} se emitió a consumidor final y no admite nota de crédito (Res. NAC-DGERCGC25-00000014, Art. 3).",
        );
    }
}
