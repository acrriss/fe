<?php

namespace App\Sri\Respuestas;

use Carbon\CarbonImmutable;

/**
 * Resultado del web service de consulta de validez (ficha técnica §8):
 * el estado vigente del comprobante en el SRI, que incluye las
 * anulaciones hechas en SRI en Línea.
 *
 * Si la consulta falla (comprobante inexistente o fuera del rango de
 * fechas consultable), el SRI no trae `estadoAutorizacion`, sino
 * `estadoConsulta` = RECHAZADA y el detalle en los mensajes.
 */
final readonly class RespuestaValidez
{
    /**
     * @param  string  $estado  AUTORIZADO, NO AUTORIZADO, PENDIENTE DE ANULAR,
     *                          ANULADO o, si la consulta falló, RECHAZADA
     * @param  array<int, MensajeSri>  $mensajes
     */
    public function __construct(
        public string $estado,
        public ?CarbonImmutable $fechaAutorizacion = null,
        public array $mensajes = [],
    ) {}

    public function autorizado(): bool
    {
        return $this->estado === 'AUTORIZADO';
    }

    public function pendienteDeAnular(): bool
    {
        return $this->estado === 'PENDIENTE DE ANULAR';
    }

    public function anulado(): bool
    {
        return $this->estado === 'ANULADO';
    }
}
