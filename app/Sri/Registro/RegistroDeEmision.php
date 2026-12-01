<?php

namespace App\Sri\Registro;

use App\Jobs\ProcesarComprobanteJob;
use App\Jobs\ReconsultarAutorizacionJob;
use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\WebhookEndpoint;
use App\Sri\Cuota\AvisarConsumoDeCuota;
use App\Sri\Data\ComprobanteData;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Enums\EventoWebhook;
use App\Sri\Exceptions\ClaveAccesoRegistrada;
use App\Sri\Exceptions\EmisionFallida;
use App\Sri\Pipeline\EmisionEnCurso;
use App\Sri\Respuestas\RespuestaAutorizacion;
use App\Sri\ValueObjects\ClaveAcceso;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;

/**
 * Persistencia del ciclo de vida de una emisión: se crea pendiente, y se
 * completa o falla según el resultado del pipeline. Lo comparten el flujo
 * síncrono (controller) y el asíncrono (job). Un comprobante que queda
 * RECIBIDO se resuelve después, con la reconsulta en segundo plano.
 */
class RegistroDeEmision
{
    public function __construct(private AvisarConsumoDeCuota $avisarConsumoDeCuota) {}

    /**
     * La clave de acceso se recibe ya calculada y se persiste aquí, no al
     * completar el pipeline: así el 202 de la emisión asíncrona ya la
     * lleva, y el job la reutiliza en vez de sortear otra.
     *
     * El payload validado se guarda cifrado mientras la emisión esté
     * pendiente: si se interrumpe, se retoma desde aquí (la cola es solo
     * transporte).
     *
     * La clave es única: si el integrador repite una que ya emitió (o, con
     * una probabilidad ínfima, se sortea la misma), el índice lo detecta
     * incluso entre peticiones simultáneas y se reporta el comprobante que
     * ya la tiene en vez de un error del servidor.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<array-key, mixed>|null  $metadata
     *
     * @throws ClaveAccesoRegistrada
     */
    public function crear(
        ComprobanteData $comprobante,
        array $payload,
        Contribuyente $contribuyente,
        ClaveAcceso $claveAcceso,
        ?string $externalId = null,
        ?array $metadata = null,
    ): Comprobante {
        try {
            $registro = $this->insertar($comprobante, $payload, $contribuyente, $claveAcceso, $externalId, $metadata);
        } catch (UniqueConstraintViolationException $excepcion) {
            $existente = Comprobante::query()
                ->where('clave_acceso', $claveAcceso->value)
                ->first();

            if ($existente === null) {
                throw $excepcion;
            }

            // la clave lleva el RUC, que ya coincide con el autenticado;
            // aun así, el id de un comprobante ajeno nunca sale
            throw ClaveAccesoRegistrada::para(
                $claveAcceso,
                $existente->contribuyente_id === $contribuyente->id ? $existente->uuid : null,
            );
        }

        // la emisión ya consume cuota al registrarse (emisionesDelMes)
        ($this->avisarConsumoDeCuota)($contribuyente);

        return $registro;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<array-key, mixed>|null  $metadata
     */
    private function insertar(
        ComprobanteData $comprobante,
        array $payload,
        Contribuyente $contribuyente,
        ClaveAcceso $claveAcceso,
        ?string $externalId,
        ?array $metadata,
    ): Comprobante {
        return Comprobante::create([
            'contribuyente_id' => $contribuyente->id,
            'tipo' => $comprobante::tipo(),
            'estado' => EstadoComprobante::Pendiente,
            'clave_acceso' => $claveAcceso->value,
            'ambiente' => $comprobante->infoTributaria->ambiente,
            'ruc' => (string) $comprobante->infoTributaria->ruc,
            'razon_social' => $comprobante->infoTributaria->razonSocial,
            'secuencial' => (string) $comprobante->infoTributaria->secuencial,
            'importe_total' => $comprobante->importeTotal(),
            'emitido_en' => $comprobante->fechaEmision()->toDateString(),
            'external_id' => $externalId,
            'metadata' => $metadata,
            'presentacion' => $comprobante->presentacion(),
            'payload' => $payload,
        ]);
    }

    /**
     * Prepara un registro fallido para reintentarlo (§5.10): vuelve a
     * pendiente, limpia los mensajes del intento anterior y refresca los
     * datos denormalizados con el payload corregido. La clave de acceso
     * se conserva: el SRI exige reutilizarla.
     *
     * @param  array<string, mixed>  $payload
     */
    public function reintentar(Comprobante $registro, ComprobanteData $comprobante, array $payload): Comprobante
    {
        $registro->update([
            'estado' => EstadoComprobante::Pendiente,
            'mensajes' => null,
            'razon_social' => $comprobante->infoTributaria->razonSocial,
            'importe_total' => $comprobante->importeTotal(),
            'emitido_en' => $comprobante->fechaEmision()->toDateString(),
            'presentacion' => $comprobante->presentacion(),
            'payload' => $payload,
        ]);

        return $registro;
    }

    public function completar(Comprobante $registro, EmisionEnCurso $emision): Comprobante
    {
        $registro->update([
            'clave_acceso' => (string) $emision->claveAcceso(),
            'xml_path' => $this->guardarXml($emision),
            'payload' => null,
            ...$this->datosDeAutorizacion($emision->autorizacion),
        ]);

        $this->publicarEventoDeEstado($registro);

        return $registro;
    }

    /**
     * Un RECIBIDO queda pendiente de que el SRI lo resuelva (hasta 24 h,
     * §5.12): su XML firmado ya está en el SRI, así que se guarda ahora
     * para tenerlo cuando llegue la autorización, y se programa la
     * reconsulta en segundo plano.
     */
    public function fallar(Comprobante $registro, EmisionFallida $fallo, EmisionEnCurso $emision): Comprobante
    {
        $estado = $this->estadoSegunEtapa($fallo->etapa);
        $recibido = $estado === EstadoComprobante::Recibido;

        $registro->update([
            'estado' => $estado,
            'clave_acceso' => $emision->claveAcceso?->value,
            'mensajes' => [$fallo->getMessage(), ...array_map(strval(...), $fallo->mensajes)],
            'payload' => null,
            ...($recibido ? ['xml_path' => $this->guardarXml($emision)] : []),
        ]);

        if ($recibido) {
            ReconsultarAutorizacionJob::programar($registro);
        }

        $this->publicarEventoDeEstado($registro);

        return $registro;
    }

    /**
     * Resuelve un comprobante RECIBIDO con la respuesta que el SRI dio en
     * una reconsulta posterior (no EN PROCESO): autorizado o no autorizado.
     */
    public function resolverAutorizacion(Comprobante $registro, RespuestaAutorizacion $respuesta): Comprobante
    {
        if ($respuesta->autorizado()) {
            $registro->update($this->datosDeAutorizacion($respuesta));
        } else {
            $fallo = EmisionFallida::comprobanteNoAutorizado($respuesta);

            $registro->update([
                'estado' => EstadoComprobante::NoAutorizado,
                'mensajes' => [$fallo->getMessage(), ...array_map(strval(...), $fallo->mensajes)],
            ]);
        }

        $this->publicarEventoDeEstado($registro);

        return $registro;
    }

    /**
     * Retoma una emisión que quedó pendiente porque quien la procesaba no
     * terminó (job perdido, petición interrumpida): se reencola con el
     * payload cifrado que conserva el registro y su misma clave. Si ya se
     * está procesando, el reencolado no la duplica (job único + candado).
     */
    public function retomar(Comprobante $registro): void
    {
        if ($registro->estado === EstadoComprobante::Pendiente && $registro->payload !== null) {
            ProcesarComprobanteJob::dispatch($registro);
        }
    }

    /**
     * La reconsulta agotó su ventana sin que el SRI resolviera: el
     * comprobante sigue RECIBIDO (el SRI lo tiene; no es un fallo), con la
     * indicación de verificarlo por la clave de acceso.
     */
    public function agotarReconsulta(Comprobante $registro): Comprobante
    {
        if ($registro->estado !== EstadoComprobante::Recibido) {
            return $registro;
        }

        $horas = ReconsultarAutorizacionJob::ventanaHoras();

        $registro->update([
            'mensajes' => [
                ...($registro->mensajes ?? []),
                "El SRI no resolvió la autorización en {$horas} h; verifique el comprobante con su clave de acceso en el portal del SRI.",
            ],
        ]);

        return $registro;
    }

    /**
     * Fallo técnico definitivo (job asíncrono agotó sus reintentos): el
     * registro queda fallido y se notifica igual que un fallo de negocio.
     */
    public function fallarPorErrorTecnico(Comprobante $registro, string $mensaje): Comprobante
    {
        $registro->update([
            'estado' => EstadoComprobante::Fallido,
            'mensajes' => [$mensaje],
            'payload' => null,
        ]);

        $this->publicarEventoDeEstado($registro);

        return $registro;
    }

    /**
     * @return array<string, mixed>
     */
    private function datosDeAutorizacion(?RespuestaAutorizacion $autorizacion): array
    {
        return [
            'estado' => EstadoComprobante::Autorizado,
            'numero_autorizacion' => $autorizacion?->numeroAutorizacion,
            'autorizado_en' => $autorizacion?->fechaAutorizacion,
            'mensajes' => array_map(strval(...), $autorizacion->mensajes ?? []),
        ];
    }

    private function guardarXml(EmisionEnCurso $emision): string
    {
        $xmlPath = "comprobantes/{$emision->claveAcceso()}.xml";
        Storage::put($xmlPath, $emision->xmlFirmado());

        return $xmlPath;
    }

    /**
     * Publica el evento de webhook que corresponde al estado final que
     * alcanzó el registro (§11). Los estados no finales (p. ej. recibido,
     * cuando el SRI aún no resuelve) no se notifican. El XML no viaja en
     * el payload: el integrador lo descarga por la API si lo necesita.
     */
    private function publicarEventoDeEstado(Comprobante $registro): void
    {
        $evento = EventoWebhook::porEstado($registro->estado);

        if ($evento !== null) {
            $this->publicarEvento($registro, $evento);
        }
    }

    /**
     * Publica un evento de comprobante con la representación del registro
     * (la misma forma que el recurso de la API, sin el XML). También lo
     * usa la conciliación de anulaciones.
     */
    public function publicarEvento(Comprobante $registro, EventoWebhook $evento): void
    {
        $contribuyente = $registro->contribuyente;

        if ($contribuyente === null) {
            return;
        }

        WebhookEndpoint::publicar($evento, $contribuyente, [
            'id' => $registro->uuid,
            'tipo' => $registro->tipo->rootElement(),
            'estado' => $registro->estado->value,
            'estadoFinal' => $registro->estado->esFinal(),
            'ambiente' => $registro->ambiente->value,
            'secuencial' => $registro->secuencial,
            'claveAcceso' => $registro->clave_acceso,
            'externalId' => $registro->external_id,
            'metadata' => $registro->metadata,
            'importeTotal' => $registro->importe_total,
            'emitidoEn' => $registro->emitido_en?->toDateString(),
            'autorizacion' => $registro->estado === EstadoComprobante::Autorizado ? [
                'numero' => $registro->numero_autorizacion,
                'fecha' => $registro->autorizado_en?->toIso8601String(),
            ] : null,
            'anulacion' => $registro->anulacion !== null ? [
                'estado' => $registro->anulacion->value,
                'anuladoEn' => $registro->anulado_en?->toIso8601String(),
            ] : null,
            'mensajes' => $registro->mensajes ?? [],
        ]);
    }

    /**
     * La etapa donde falló la emisión determina el estado final. Si el SRI
     * no resolvió la autorización a tiempo, el comprobante queda RECIBIDO
     * (estado no final: puede consultarse de nuevo con la clave de acceso).
     */
    private function estadoSegunEtapa(string $etapa): EstadoComprobante
    {
        return match ($etapa) {
            'recepcion' => EstadoComprobante::Devuelto,
            'autorizacion' => EstadoComprobante::NoAutorizado,
            'autorizacion_pendiente' => EstadoComprobante::Recibido,
            default => EstadoComprobante::Fallido,
        };
    }
}
