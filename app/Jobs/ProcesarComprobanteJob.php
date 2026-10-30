<?php

namespace App\Jobs;

use App\Models\Comprobante;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\Exceptions\EmisionFallida;
use App\Sri\Pipeline\EmisionEnCurso;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\ValueObjects\ClaveAcceso;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Emisión asíncrona: ejecuta el MISMO pipeline que el endpoint síncrono y
 * persiste el resultado en el registro.
 *
 * Ni el certificado de firma ni el payload viajan en el job: se leen del
 * registro al procesar (el payload, cifrado en la BD, y la clave de acceso
 * ya respondida al cliente). Así la cola es solo transporte y una emisión
 * perdida se retoma desde la BD (comprobantes:reconciliar). El job va
 * cifrado de todos modos (ShouldBeEncrypted).
 *
 * Es único por comprobante: reencolarlo mientras siga vivo no lo duplica.
 *
 * Una emisión nunca corre dos veces a la vez (bloqueo por comprobante,
 * compartido con la reconsulta) y una entrega duplicada de la cola sobre
 * un registro que ya no está pendiente no hace nada: enviar dos veces la
 * misma clave al SRI produce resultados contradictorios.
 */
class ProcesarComprobanteJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public int $timeout = 120;

    public function __construct(public Comprobante $registro) {}

    public function handle(EmitirComprobante $pipeline, RegistroDeEmision $registro): void
    {
        if ($this->registro->refresh()->estado !== EstadoComprobante::Pendiente) {
            return;
        }

        $contribuyente = $this->registro->contribuyente
            ?? throw new \RuntimeException('El registro no tiene contribuyente asociado.');

        $payload = $this->registro->payload
            ?? throw new \RuntimeException('El registro pendiente no conserva el payload del comprobante.');

        $emision = new EmisionEnCurso(
            comprobante: $this->registro->tipo->dataClass()::from($payload),
            certificado: $contribuyente->certificadoFirma(),
            leyendas: $contribuyente->leyendasEmisor(),
        );

        // §5.10: la misma clave que ya se entregó (o la del intento previo)
        if ($this->registro->clave_acceso !== null) {
            $emision->claveAcceso = ClaveAcceso::fromString($this->registro->clave_acceso);
        }

        try {
            $registro->completar($this->registro, $pipeline->emitir($emision));
        } catch (EmisionFallida $fallo) {
            // Fallo de negocio (devuelto/no autorizado): el job terminó su
            // trabajo correctamente, el resultado vive en el registro.
            $registro->fallar($this->registro, $fallo, $emision);
        }
    }

    /**
     * Fallo técnico agotados los reintentos (SRI caído, error inesperado).
     */
    public function failed(?Throwable $excepcion): void
    {
        // otra entrega del mismo job pudo resolverlo: no pisar su resultado
        if ($this->registro->refresh()->estado !== EstadoComprobante::Pendiente) {
            return;
        }

        app(RegistroDeEmision::class)->fallarPorErrorTecnico(
            $this->registro,
            'La emisión falló por un error técnico; reintente más tarde.',
        );
    }

    public function uniqueId(): string
    {
        return $this->registro->uuid;
    }

    /**
     * Holgura sobre la vida máxima del job (3 intentos con backoff): si se
     * perdiera, el candado caduca y el reconciliador puede reencolarlo.
     */
    public function uniqueFor(): int
    {
        return 3600;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [self::bloqueo($this->registro)->releaseAfter(15)];
    }

    /**
     * Bloqueo de la emisión de un comprobante, compartido por todos los
     * jobs que hablan con el SRI sobre él. Caduca por encima del timeout
     * del job más largo, por si un worker muere sin liberarlo.
     */
    public static function bloqueo(Comprobante $registro): WithoutOverlapping
    {
        return new WithoutOverlapping("emision:{$registro->uuid}")
            ->shared()
            ->expireAfter(180);
    }
}
