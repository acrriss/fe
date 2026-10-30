<?php

namespace App\Http\Middleware;

use App\Http\Resources\ComprobanteResource;
use App\Models\ClaveIdempotencia;
use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Sri\Registro\RegistroDeEmision;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotencia de emisión (§11): si la petición trae la cabecera
 * `Idempotency-Key`, el resultado se guarda asociado a la clave (única
 * por contribuyente) y cualquier reintento con la misma clave devuelve
 * la respuesta original en vez de re-ejecutar — un POS puede reintentar
 * tras un timeout sin riesgo de duplicar la emisión.
 *
 *  - misma clave + mismo payload → respuesta original (Idempotency-Replayed)
 *  - misma clave + otro payload  → 409 (clave mal reutilizada)
 *  - petición original en curso  → 409 (reintentar en unos segundos)
 *  - petición original sin respuesta (5xx o proceso muerto) que ya había
 *    registrado su comprobante → se retoma ESE comprobante (202 con su
 *    estado) en vez de emitir otro con el mismo secuencial
 *
 * Solo se guardan desenlaces deterministas (2xx/4xx de negocio); ante
 * un 5xx o límites (401/403/429) la clave se libera para reintentar, salvo
 * que ya tenga comprobante: entonces queda interrumpida, para retomarlo.
 */
class ManejarIdempotencia
{
    public const string CABECERA = 'Idempotency-Key';

    public function __construct(private readonly RegistroDeEmision $registroDeEmision) {}

    /**
     * Asocia el comprobante que registró esta petición a su Idempotency-Key
     * (si la trae). Se llama antes de hablar con el SRI.
     */
    public static function vincular(Request $request, Comprobante $comprobante): void
    {
        $clave = $request->attributes->get(self::class);

        if ($clave instanceof ClaveIdempotencia) {
            $clave->update(['comprobante_id' => $comprobante->id]);
        }
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $clave = (string) $request->header(self::CABECERA, '');
        $contribuyente = ResolverContribuyente::de($request);

        if ($clave === '' || $contribuyente === null) {
            return $next($request);
        }

        abort_if(strlen($clave) > 255, 422, 'La cabecera Idempotency-Key no debe exceder 255 caracteres.');

        $huella = $this->huella($request);

        $existente = ClaveIdempotencia::query()
            ->where('contribuyente_id', $contribuyente->id)
            ->where('clave', $clave)
            ->first();

        if ($existente !== null && ! $existente->expirada()) {
            if ($existente->respondida()) {
                abort_if(
                    $existente->huella !== $huella,
                    409,
                    'La Idempotency-Key ya fue usada con un payload distinto.',
                );

                return $this->reproducir($existente);
            }

            abort_if(
                $existente->enCursoVigente(),
                409,
                'La petición original con esta Idempotency-Key sigue en curso; reintente en unos segundos.',
            );

            $comprobante = $existente->comprobante;

            if ($comprobante !== null) {
                abort_if(
                    $existente->huella !== $huella,
                    409,
                    'La Idempotency-Key ya fue usada con un payload distinto.',
                );

                return $this->retomar($comprobante);
            }
        }

        // clave expirada, o petición sin respuesta que no llegó a registrar
        // comprobante: se libera
        $existente?->delete();

        return $this->procesarYGuardar($request, $next, $contribuyente, $clave, $huella);
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    private function procesarYGuardar(
        Request $request,
        Closure $next,
        Contribuyente $contribuyente,
        string $clave,
        string $huella,
    ): Response {
        try {
            $registro = ClaveIdempotencia::create([
                'contribuyente_id' => $contribuyente->id,
                'clave' => $clave,
                'huella' => $huella,
            ]);
        } catch (UniqueConstraintViolationException) {
            // carrera: otra petición registró la clave hace un instante
            abort(409, 'La petición original con esta Idempotency-Key sigue en curso; reintente en unos segundos.');
        }

        $request->attributes->set(self::class, $registro);

        $respuesta = $next($request);

        if ($this->esDesenlaceDeterminista($respuesta)) {
            $registro->update([
                'codigo_http' => $respuesta->getStatusCode(),
                'respuesta' => (string) $respuesta->getContent(),
            ]);
        } elseif ($registro->comprobante_id !== null) {
            // 5xx con el comprobante ya registrado: la clave queda
            // interrumpida para que el reintento lo retome
            $registro->update(['codigo_http' => $respuesta->getStatusCode()]);
        } else {
            // 5xx o rechazo transitorio: liberar la clave para reintentar
            $registro->delete();
        }

        return $respuesta;
    }

    /**
     * Responde con el estado actual del comprobante de la petición original
     * y, si sigue pendiente, reencola su emisión (sin duplicarla si ya está
     * en proceso).
     */
    private function retomar(Comprobante $comprobante): Response
    {
        $this->registroDeEmision->retomar($comprobante);

        return new ComprobanteResource($comprobante)
            ->response()
            ->setStatusCode($comprobante->estado->esFinal() ? 200 : 202)
            ->header('Idempotency-Replayed', 'true');
    }

    private function reproducir(ClaveIdempotencia $registro): Response
    {
        return response((string) $registro->respuesta, (int) $registro->codigo_http, [
            'Content-Type' => 'application/json',
            'Idempotency-Replayed' => 'true',
        ]);
    }

    /**
     * La huella ata la clave al request exacto: método, URI (incluye
     * ?async=1) y cuerpo crudo.
     */
    private function huella(Request $request): string
    {
        return hash('sha256', $request->method().'|'.$request->getRequestUri().'|'.$request->getContent());
    }

    /**
     * Solo se cachean desenlaces de negocio (emitido, devuelto, payload
     * inválido…), nunca errores transitorios que el cliente debe poder
     * reintentar con la misma clave.
     */
    private function esDesenlaceDeterminista(Response $respuesta): bool
    {
        $codigo = $respuesta->getStatusCode();

        return $codigo < 500 && ! in_array($codigo, [401, 403, 429], true);
    }
}
