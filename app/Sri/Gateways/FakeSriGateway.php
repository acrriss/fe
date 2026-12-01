<?php

namespace App\Sri\Gateways;

use App\Sri\Contracts\SriGateway;
use App\Sri\Enums\Ambiente;
use App\Sri\Respuestas\MensajeSri;
use App\Sri\Respuestas\RespuestaAutorizacion;
use App\Sri\Respuestas\RespuestaRecepcion;
use App\Sri\Respuestas\RespuestaValidez;
use App\Sri\ValueObjects\ClaveAcceso;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Doble de pruebas del SRI: autoriza todo por defecto y permite simular
 * devoluciones o rechazos. Registra lo que recibe para las aserciones.
 */
final class FakeSriGateway implements SriGateway
{
    private const string FALLO_TECNICO = 'fallo-tecnico';

    public ?string $xmlRecibido = null;

    public ?ClaveAcceso $claveConsultada = null;

    private bool $devolver = false;

    private bool $rechazar = false;

    private bool $enProcesamiento = false;

    private bool $caidoEnAutorizacion = false;

    public int $consultasDeAutorizacion = 0;

    /**
     * Claves consultadas en el WS de validez, en orden.
     *
     * @var array<int, string>
     */
    public array $consultasDeValidez = [];

    /**
     * Estado que el WS de validez responde por clave de acceso; las que no
     * están aquí responden AUTORIZADO.
     *
     * @var array<string, string>
     */
    private array $validez = [];

    /**
     * Mensaje con el que recepción devuelve los comprobantes, si se fijó
     * uno con devolverEnRecepcion().
     */
    private ?MensajeSri $devolucionEnRecepcion = null;

    /**
     * Simula el estado vigente de un comprobante en el SRI (p. ej. una
     * anulación hecha en SRI en Línea): PENDIENTE DE ANULAR, ANULADO,
     * RECHAZADA…
     */
    public function responderValidez(string $claveAcceso, string $estado): self
    {
        $this->validez[$claveAcceso] = $estado;

        return $this;
    }

    /**
     * Simula un fallo técnico (SRI caído, timeout) al consultar la validez
     * de una clave.
     */
    public function fallarConsultaDeValidez(string $claveAcceso): self
    {
        return $this->responderValidez($claveAcceso, self::FALLO_TECNICO);
    }

    public function devolverComprobantes(): self
    {
        $this->devolver = true;

        return $this;
    }

    /**
     * Recepción devuelve con un código concreto de la tabla de errores
     * (p. ej. 43, clave de acceso registrada).
     */
    public function devolverEnRecepcion(string $identificador, string $mensaje): self
    {
        $this->devolucionEnRecepcion = new MensajeSri($identificador, $mensaje, 'ERROR');

        return $this;
    }

    public function rechazarAutorizacion(): self
    {
        $this->rechazar = true;

        return $this;
    }

    /**
     * El SRI recibe pero aún no resuelve la autorización (PPR, §5.12).
     */
    public function dejarEnProcesamiento(): self
    {
        $this->enProcesamiento = true;

        return $this;
    }

    /**
     * El SRI recibe el comprobante pero el servicio de autorización no
     * responde (error técnico, no de negocio: p. ej. un SoapFault).
     */
    public function caerseEnAutorizacion(): self
    {
        $this->caidoEnAutorizacion = true;

        return $this;
    }

    /**
     * Vuelve a autorizar (p. ej. tras simular un rechazo, para probar el
     * reintento del comprobante corregido).
     */
    public function autorizarDeNuevo(): self
    {
        $this->rechazar = false;
        $this->devolver = false;
        $this->enProcesamiento = false;
        $this->caidoEnAutorizacion = false;

        return $this;
    }

    public function recibir(string $xmlFirmado, Ambiente $ambiente): RespuestaRecepcion
    {
        $this->xmlRecibido = $xmlFirmado;

        if ($this->devolucionEnRecepcion !== null) {
            return new RespuestaRecepcion('DEVUELTA', [$this->devolucionEnRecepcion]);
        }

        if ($this->devolver) {
            return new RespuestaRecepcion('DEVUELTA', [
                new MensajeSri('45', 'ERROR SECUENCIAL REGISTRADO', 'ERROR'),
            ]);
        }

        return new RespuestaRecepcion('RECIBIDA');
    }

    public function autorizar(ClaveAcceso $claveAcceso, Ambiente $ambiente): RespuestaAutorizacion
    {
        $this->claveConsultada = $claveAcceso;
        $this->consultasDeAutorizacion++;

        if ($this->caidoEnAutorizacion) {
            throw new RuntimeException('Could not connect to host');
        }

        if ($this->enProcesamiento) {
            return new RespuestaAutorizacion('EN PROCESO');
        }

        if ($this->rechazar) {
            return new RespuestaAutorizacion('NO AUTORIZADO', mensajes: [
                new MensajeSri('60', 'CLAVE ACCESO REGISTRADA', 'ERROR'),
            ]);
        }

        return new RespuestaAutorizacion(
            estado: 'AUTORIZADO',
            numeroAutorizacion: (string) $claveAcceso,
            fechaAutorizacion: CarbonImmutable::now(),
        );
    }

    public function consultarEstado(ClaveAcceso $claveAcceso, Ambiente $ambiente): RespuestaValidez
    {
        $this->consultasDeValidez[] = $claveAcceso->value;

        $estado = $this->validez[$claveAcceso->value] ?? 'AUTORIZADO';

        if ($estado === self::FALLO_TECNICO) {
            throw new RuntimeException('El SRI no respondió la consulta de validez.');
        }

        if ($estado === 'RECHAZADA') {
            return new RespuestaValidez($estado, mensajes: [
                new MensajeSri('99', 'ERROR AL CONSULTAR DATOS DEL SERVICIO WEB', 'ERROR'),
            ]);
        }

        return new RespuestaValidez($estado, fechaAutorizacion: CarbonImmutable::now());
    }
}
