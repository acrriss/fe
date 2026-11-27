<?php

namespace App\Http\Middleware;

use App\Models\Notificacion;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // el panel de contribuyentes autentica por sesión web; el de
        // partners, por su propio guard de sesión
        $user = $request->user('web');
        $contribuyente = $user?->contribuyente;
        $partner = $request->user('partner-web');

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user?->only(['id', 'name', 'email']),
                'contribuyente' => $contribuyente === null ? null : [
                    ...$contribuyente->only(['uuid', 'ruc', 'razon_social', 'nombre_comercial']),
                    'tiene_certificado' => $contribuyente->tieneCertificado(),
                    'tiene_logo' => $contribuyente->logo_path !== null,
                ],
                'partner' => $partner?->only(['uuid', 'nombre', 'slug', 'email']),
            ],
            // campana del panel: closure para no consultar en respuestas
            // que no son Inertia ni en el panel de partners. Nombre propio
            // y no `notificaciones`: un prop de página con la misma clave
            // lo reemplazaría (le pasó al listado "Ver todas")
            'campana' => fn (): ?array => $user === null ? null : [
                'no_leidas' => $user->unreadNotifications()->count(),
                'recientes' => $user->notifications()
                    ->limit(5)
                    ->get()
                    ->map(fn (Notificacion $notificacion): array => $notificacion->paraPanel())
                    ->all(),
            ],
            'flash' => [
                'exito' => $request->session()->get('exito'),
                'token' => $request->session()->get('token'),
                'enlace_certificado' => $request->session()->get('enlace_certificado'),
            ],
        ];
    }
}
