<?php

namespace App\Sri\Respuestas;

/**
 * Resultado del web service de recepción: RECIBIDA o DEVUELTA.
 */
final readonly class RespuestaRecepcion
{
    /**
     * Errores de recepción que no señalan un defecto del comprobante sino
     * que el SRI ya tiene su clave: 43 (clave de acceso registrada) y 70
     * (clave de acceso en procesamiento), tabla de errores de la ficha.
     */
    private const array CODIGOS_DE_CLAVE_YA_EN_EL_SRI = ['43', '70'];

    /**
     * @param  array<int, MensajeSri>  $mensajes
     */
    public function __construct(
        public string $estado,
        public array $mensajes = [],
    ) {}

    public function recibida(): bool
    {
        return $this->estado === 'RECIBIDA';
    }

    /**
     * Devuelto porque el SRI ya tiene esta clave: la recibió en un intento
     * anterior cuya respuesta se perdió, o aún la procesa. No hay nada que
     * corregir y no se debe reenviar ni generar otra clave (nota 2 de la
     * tabla de errores, §9.18): el desenlace lo da la autorización.
     */
    public function claveYaEnElSri(): bool
    {
        foreach ($this->mensajes as $mensaje) {
            if (in_array($mensaje->identificador, self::CODIGOS_DE_CLAVE_YA_EN_EL_SRI, true)) {
                return true;
            }
        }

        return false;
    }
}
