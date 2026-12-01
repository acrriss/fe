<?php

namespace App\Sri\Exceptions;

use App\Sri\Enums\CodigoError;
use App\Sri\Enums\EstadoComprobante;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Error de la API con código estable (`codigo`) para que el integrador lo
 * distinga sin depender del texto. Se renderiza como
 * `{message, codigo}` con su estado HTTP y cabeceras (p. ej. Retry-After).
 */
final class ErrorDeApi extends HttpException
{
    /** Segundos sugeridos antes de volver sobre algo aún en curso. */
    public const int ESPERA_EN_CURSO = 5;

    /**
     * @param  array<string, string>  $cabeceras
     */
    private function __construct(
        public readonly CodigoError $codigo,
        string $mensaje,
        array $cabeceras = [],
    ) {
        parent::__construct($codigo->estadoHttp(), $mensaje, null, $cabeceras);
    }

    public static function certificadoNoConfigurado(): self
    {
        return new self(
            CodigoError::CertificadoNoConfigurado,
            'El contribuyente no tiene un certificado de firma configurado.',
        );
    }

    public static function idempotenciaEnCurso(): self
    {
        return new self(
            CodigoError::IdempotenciaEnCurso,
            'La petición original con esta Idempotency-Key sigue en curso; reintente en unos segundos.',
            ['Retry-After' => (string) self::ESPERA_EN_CURSO],
        );
    }

    /**
     * Otro proceso (el job de la emisión asíncrona o la reconsulta) está
     * hablando con el SRI sobre este comprobante: no se envía dos veces.
     */
    public static function emisionEnCurso(): self
    {
        return new self(
            CodigoError::EmisionEnCurso,
            'El comprobante tiene una emisión en curso; consulte su estado en unos segundos.',
            ['Retry-After' => (string) self::ESPERA_EN_CURSO],
        );
    }

    public static function idempotenciaPayloadDistinto(): self
    {
        return new self(
            CodigoError::IdempotenciaPayloadDistinto,
            'La Idempotency-Key ya fue usada con un payload distinto.',
        );
    }

    public static function estadoNoReintentable(EstadoComprobante $estado): self
    {
        return new self(
            CodigoError::EstadoNoReintentable,
            "Solo se reintentan emisiones devueltas, no autorizadas o fallidas (estado actual: {$estado->value}).",
        );
    }

    public static function cuotaAgotada(): self
    {
        return new self(
            CodigoError::CuotaAgotada,
            'La cuota mensual del plan está agotada.',
            self::hastaQueRenueve(),
        );
    }

    public static function sublimiteAgotado(): self
    {
        return new self(
            CodigoError::SublimiteAgotado,
            'El sublímite mensual que el partner fijó a este contribuyente está agotado.',
            self::hastaQueRenueve(),
        );
    }

    /**
     * Las cuotas se renuevan el primer día del mes siguiente (hora de
     * Ecuador): Retry-After dice cuánto falta, salvo que antes se amplíen.
     *
     * @return array{Retry-After: string}
     */
    private static function hastaQueRenueve(): array
    {
        $segundos = (int) ceil(now()->diffInSeconds(now()->addMonthNoOverflow()->startOfMonth()));

        return ['Retry-After' => (string) max(1, $segundos)];
    }
}
