<?php

namespace App\Sri\Anulacion;

use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Enums\EventoWebhook;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\Respuestas\RespuestaValidez;
use App\Sri\ValueObjects\ClaveAcceso;
use Illuminate\Support\Facades\Log;

/**
 * Concilia una anulación en curso con el estado que reporta la consulta
 * de validez del SRI (§8). El SRI no tiene un servicio para anular: el
 * emisor lo hace en SRI en Línea y fe solo puede observar el resultado.
 *
 * Al resolverse (anulado, sin efecto o vencida) publica el webhook
 * correspondiente: el emisor debe informar al receptor cualquier cambio
 * de estado del comprobante (Res. NAC-DGERCGC25-00000014, disposición
 * reformatoria primera).
 *
 * Un error técnico de la consulta (SoapFault) sube tal cual: la anulación
 * sigue en curso y la próxima conciliación vuelve a intentarlo.
 */
class ConciliarAnulacion
{
    public function __construct(
        private SriGateway $gateway,
        private RegistroDeEmision $registro,
    ) {}

    public function __invoke(Comprobante $comprobante): void
    {
        if ($comprobante->anulacion?->enCurso() !== true || $comprobante->clave_acceso === null) {
            return;
        }

        $validez = $this->gateway->consultarEstado(
            ClaveAcceso::fromString($comprobante->clave_acceso),
            $comprobante->ambiente,
        );

        if (! $validez->autorizado() && ! $validez->pendienteDeAnular() && ! $validez->anulado()) {
            Log::warning('La consulta de validez del SRI no devolvió un estado conciliable.', [
                'comprobante' => $comprobante->uuid,
                'estado' => $validez->estado,
                'mensajes' => array_map(strval(...), $validez->mensajes),
            ]);
        }

        $anulacion = $this->resolver($comprobante, $comprobante->anulacion, $validez);

        if ($anulacion === $comprobante->anulacion) {
            return;
        }

        $comprobante->update([
            'anulacion' => $anulacion,
            'anulado_en' => $anulacion === EstadoAnulacion::Anulado ? now() : null,
        ]);

        $evento = EventoWebhook::porAnulacion($anulacion);

        if ($evento !== null) {
            $this->registro->publicarEvento($comprobante, $evento);
        }
    }

    /**
     * Un comprobante que estuvo PENDIENTE DE ANULAR y vuelve a AUTORIZADO
     * es una anulación que el receptor rechazó o dejó sin respuesta
     * (Art. 4). Pasado el fin de la conciliación, lo que siga en curso se
     * da por resuelto: sin efecto si llegó a estar pendiente, vencida si
     * el SRI nunca la registró.
     */
    private function resolver(Comprobante $comprobante, EstadoAnulacion $actual, RespuestaValidez $validez): EstadoAnulacion
    {
        if ($validez->anulado()) {
            return EstadoAnulacion::Anulado;
        }

        $fueRegistradaPorElSri = $validez->pendienteDeAnular() || $actual === EstadoAnulacion::PendienteDeAnular;

        if ($validez->autorizado() && $actual === EstadoAnulacion::PendienteDeAnular) {
            return EstadoAnulacion::SinEfecto;
        }

        if ($this->terminoLaConciliacion($comprobante)) {
            return $fueRegistradaPorElSri ? EstadoAnulacion::SinEfecto : EstadoAnulacion::Vencida;
        }

        return $validez->pendienteDeAnular() ? EstadoAnulacion::PendienteDeAnular : $actual;
    }

    private function terminoLaConciliacion(Comprobante $comprobante): bool
    {
        $emitidoEn = $comprobante->emitido_en ?? $comprobante->created_at ?? now();

        return now()->greaterThan(PlazoAnulacion::finDeConciliacion($comprobante->tipo, $emitidoEn));
    }
}
