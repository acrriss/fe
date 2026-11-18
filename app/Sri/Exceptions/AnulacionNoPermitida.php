<?php

namespace App\Sri\Exceptions;

use App\Sri\Enums\EstadoComprobante;
use App\Sri\Enums\TipoComprobante;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * El comprobante no se puede anular. Puede ser por su estado en fe (no
 * está autorizado o ya está anulado: un conflicto con el recurso) o por la
 * normativa (Res. NAC-DGERCGC25-00000014: consumidor final, fuera de
 * plazo).
 */
final class AnulacionNoPermitida extends RuntimeException
{
    private function __construct(string $message, public readonly bool $porEstado)
    {
        parent::__construct($message);
    }

    public static function yaAnulado(): self
    {
        return new self('El comprobante ya está anulado en el SRI.', porEstado: true);
    }

    public static function noAutorizado(EstadoComprobante $estado): self
    {
        return new self(
            "Solo se anulan comprobantes autorizados (estado actual: {$estado->value}). Uno devuelto o no autorizado no tiene validez tributaria: corríjalo y reintente, o descártelo.",
            porEstado: true,
        );
    }

    public static function aConsumidorFinal(): self
    {
        return new self(
            'Una factura a consumidor final no se puede anular una vez transmitida al SRI, ni con nota de crédito (Res. NAC-DGERCGC25-00000014, Art. 3).',
            porEstado: false,
        );
    }

    public static function fueraDePlazo(TipoComprobante $tipo, CarbonImmutable $limite): self
    {
        $alternativa = match ($tipo) {
            TipoComprobante::Factura, TipoComprobante::LiquidacionCompra => 'Emita una nota de crédito que lo referencie (Art. 2).',
            default => 'Las retenciones y los documentos complementarios solo se anulan en línea, así que este ya no puede anularse (Art. 2).',
        };

        return new self(
            "El plazo para anular en línea venció el {$limite->format('d/m/Y')}: día 7 del mes siguiente a la emisión (Res. NAC-DGERCGC25-00000014, Art. 3). {$alternativa}",
            porEstado: false,
        );
    }
}
