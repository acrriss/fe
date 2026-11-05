<?php

namespace App\Sri\Exceptions;

use App\Sri\ValueObjects\ClaveAcceso;
use RuntimeException;

/**
 * Ya existe un comprobante con la clave de acceso de la emisión. La clave
 * es única (§5.2): una segunda emisión con ella es un reenvío del mismo
 * comprobante o un secuencial/código numérico repetido por el integrador.
 */
final class ClaveAccesoRegistrada extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly ClaveAcceso $claveAcceso,
        public readonly ?string $comprobanteId,
    ) {
        parent::__construct($message);
    }

    public static function para(ClaveAcceso $claveAcceso, ?string $comprobanteId): self
    {
        $reintento = $comprobanteId !== null
            ? "si fue rechazado, reenvíelo con POST /api/v1/comprobantes/{$comprobanteId}/reintentar; "
            : '';

        return new self(
            "Ya existe un comprobante con la clave de acceso {$claveAcceso}: {$reintento}si es una venta nueva, use otro secuencial o código numérico.",
            $claveAcceso,
            $comprobanteId,
        );
    }
}
