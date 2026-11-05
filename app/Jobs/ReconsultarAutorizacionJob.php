<?php

namespace App\Jobs;

use App\Models\Comprobante;
use App\Sri\Registro\RegistroDeEmision;
use App\Sri\Registro\ResolverAutorizacionPendiente;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reconsulta en segundo plano la autorización de un comprobante RECIBIDO.
 *
 * El SRI tiene hasta 24 h para resolverlo (§5.12, §7.5): mientras responda
 * EN PROCESO el job se libera de vuelta a la cola con esperas crecientes
 * (sri.autorizacion.reconsulta.esperas) en vez de dormir el worker. Los
 * errores técnicos (SRI caído) se reintentan con las mismas esperas hasta
 * agotar la ventana, contada desde que el comprobante quedó RECIBIDO.
 *
 * Es único por comprobante: el reconciliador puede reencolarlo sin
 * duplicarlo mientras haya una reconsulta viva.
 */
class ReconsultarAutorizacionJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public function __construct(public Comprobante $registro)
    {
        $this->onQueue(config()->string('sri.colas.autorizacion'));
    }

    /**
     * Primera reconsulta tras las consultas que ya hizo la emisión.
     */
    public static function programar(Comprobante $registro): void
    {
        static::dispatch($registro)->delay(self::esperas()[0]);
    }

    public function handle(ResolverAutorizacionPendiente $resolver): void
    {
        if ($resolver($this->registro->refresh())) {
            return;
        }

        $esperas = self::esperas();

        $this->release($esperas[min($this->attempts(), count($esperas) - 1)]);
    }

    /**
     * Ventana agotada sin respuesta del SRI: el comprobante sigue RECIBIDO
     * (no es un fallo: el SRI lo tiene) y queda anotado para revisión.
     */
    public function failed(?Throwable $excepcion): void
    {
        app(RegistroDeEmision::class)->agotarReconsulta($this->registro->refresh());

        Log::warning('El SRI no resolvió la autorización dentro de la ventana de reconsulta.', [
            'comprobante' => $this->registro->uuid,
            'claveAcceso' => $this->registro->clave_acceso,
            'error' => $excepcion?->getMessage(),
        ]);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [ProcesarComprobanteJob::bloqueo($this->registro)->releaseAfter(30)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::esperas();
    }

    public function retryUntil(): DateTimeInterface
    {
        return ($this->registro->updated_at ?? now())
            ->toImmutable()
            ->addHours(self::ventanaHoras());
    }

    public function uniqueId(): string
    {
        return $this->registro->uuid;
    }

    /**
     * El candado de unicidad caduca poco después de la ventana: si el job
     * se perdiera (p. ej. Redis reiniciado), no bloquea al reconciliador.
     */
    public function uniqueFor(): int
    {
        return (self::ventanaHoras() + 1) * 3600;
    }

    public static function ventanaHoras(): int
    {
        return max(1, config()->integer('sri.autorizacion.reconsulta.ventana_horas'));
    }

    /**
     * @return non-empty-list<int>
     */
    private static function esperas(): array
    {
        $esperas = array_values(array_filter(
            config()->array('sri.autorizacion.reconsulta.esperas'),
            fn (mixed $espera): bool => is_int($espera) && $espera > 0,
        ));

        return $esperas !== [] ? $esperas : [60];
    }
}
