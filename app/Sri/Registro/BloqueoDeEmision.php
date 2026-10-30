<?php

namespace App\Sri\Registro;

use App\Models\Comprobante;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Candado de la emisión de un comprobante: mientras alguien habla con el
 * SRI sobre él (emisión síncrona, ProcesarComprobanteJob o la reconsulta),
 * nadie más puede hacerlo. Enviar dos veces la misma clave a la vez
 * produce resultados contradictorios.
 *
 * Los jobs lo toman con WithoutOverlapping sobre esta misma clave; el
 * flujo síncrono, con durante().
 */
final class BloqueoDeEmision
{
    /**
     * Vida máxima del candado, por encima del job más largo: si quien lo
     * tiene muere sin liberarlo, caduca solo.
     */
    public const int SEGUNDOS = 180;

    public static function clave(Comprobante $registro): string
    {
        return "emision:{$registro->uuid}";
    }

    /**
     * Ejecuta la emisión con el candado tomado; espera unos segundos si lo
     * tiene otro (p. ej. una reconsulta que está terminando).
     *
     * @template T
     *
     * @param  Closure(): T  $emitir
     * @return T
     *
     * @throws LockTimeoutException si otro proceso sigue emitiéndolo
     */
    public static function durante(Comprobante $registro, Closure $emitir): mixed
    {
        return Cache::lock(self::clave($registro), self::SEGUNDOS)->block(5, $emitir);
    }
}
