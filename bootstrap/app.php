<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Sri\Enums\CodigoError;
use App\Sri\Exceptions\AnulacionNoPermitida;
use App\Sri\Exceptions\ClaveAccesoRegistrada;
use App\Sri\Exceptions\DatoInvalido;
use App\Sri\Exceptions\ErrorDeApi;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->throttleApi();

        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        // Cada panel tiene su propio login: los invitados de las rutas de
        // partner van al suyo, el resto al del panel de contribuyentes.
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->routeIs('partner.*')
            ? route('partner.login')
            : route('login'));

        // Y su propio inicio: quien ya tiene sesión y vuelve a la pantalla de
        // login aterriza en el panel que le corresponde, no en el otro.
        $middleware->redirectUsersTo(fn (Request $request): string => $request->routeIs('partner.*')
            ? route('partner.inicio')
            : route('panel.inicio'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La API siempre responde JSON, pida lo que pida el cliente.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        // Un dato que viola la ficha del SRI es un error del payload (422),
        // no un error del servidor.
        $exceptions->render(function (DatoInvalido $excepcion, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $excepcion->getMessage(),
                    'errors' => ['comprobante' => [$excepcion->getMessage()]],
                ], 422);
            }

            return null;
        });

        // Una anulación que la normativa no permite es un 422 accionable; si
        // es por el estado del comprobante (no autorizado, ya anulado), un
        // conflicto con el recurso (409).
        $exceptions->render(function (AnulacionNoPermitida $excepcion, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $excepcion->getMessage(),
                    'errors' => ['anulacion' => [$excepcion->getMessage()]],
                ], $excepcion->porEstado ? 409 : 422);
            }

            return null;
        });

        // Una clave de acceso repetida choca con un comprobante que ya
        // existe (409): se devuelve su id para reintentarlo o consultarlo.
        $exceptions->render(function (ClaveAccesoRegistrada $excepcion, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $excepcion->getMessage(),
                    'codigo' => CodigoError::ClaveAccesoRegistrada->value,
                    'id' => $excepcion->comprobanteId,
                    'claveAcceso' => $excepcion->claveAcceso->value,
                ], 409);
            }

            return null;
        });

        // Errores con código estable (`codigo`): el integrador los distingue
        // sin leer el texto, que puede cambiar.
        $exceptions->render(function (ErrorDeApi $excepcion, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $excepcion->getMessage(),
                    'codigo' => $excepcion->codigo->value,
                ], $excepcion->getStatusCode(), $excepcion->getHeaders());
            }

            return null;
        });

        // El límite por minuto conserva las cabeceras del limitador
        // (Retry-After, X-RateLimit-*) y suma su código.
        $exceptions->render(function (ThrottleRequestsException $excepcion, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Se superó el límite de peticiones por minuto; reintente cuando indique Retry-After.',
                    'codigo' => CodigoError::LimitePorMinuto->value,
                ], 429, $excepcion->getHeaders());
            }

            return null;
        });
    })->create();
