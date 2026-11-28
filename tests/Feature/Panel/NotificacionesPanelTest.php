<?php

use App\Models\Contribuyente;
use App\Models\Notificacion;
use App\Models\Partner;
use App\Models\User;
use App\Models\Vinculacion;
use App\Notifications\CertificadoPorVencer;
use App\Notifications\VinculacionSolicitada;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Usuario de una cuenta directa autenticado por sesión web (panel).
 */
function usuario_del_panel(): User
{
    $contribuyente = Contribuyente::factory()->conCertificado()->create(['razon_social' => 'Comercial Andina S.A.']);
    $user = User::factory()->create(['contribuyente_id' => $contribuyente->id]);
    test()->actingAs($user);

    return $user;
}

/**
 * Envía de verdad (canal database) el aviso de una solicitud nueva al
 * usuario y devuelve la vinculación.
 */
function notificar_vinculacion(User $user): Vinculacion
{
    $vinculacion = Vinculacion::factory()->create([
        'contribuyente_id' => $user->contribuyente_id,
        'partner_id' => Partner::factory()->create(['nombre' => 'POS Andino'])->id,
    ]);

    $user->notify(new VinculacionSolicitada($vinculacion, 'POS Andino', 'Comercial Andina S.A.'));

    return $vinculacion;
}

/**
 * Envía un aviso informativo (no requiere acción) al usuario.
 */
function notificar_certificado(User $user): void
{
    $user->notify(new CertificadoPorVencer(7, today()->addDays(7)));
}

describe('campana del panel', function () {
    it('comparte el número de no leídas y las 5 más recientes', function () {
        $user = usuario_del_panel();
        foreach (range(1, 6) as $_) {
            notificar_vinculacion($user);
        }
        $user->notifications()->first()?->markAsRead();

        $this->get(route('panel.inicio'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campana.no_leidas', 5)
                ->count('campana.recientes', 5)
                ->where('campana.recientes.0.titulo', 'Solicitud de vinculación')
                ->where('campana.recientes.0.mensaje', 'POS Andino solicita emitir comprobantes a nombre de Comercial Andina S.A.')
                ->where('campana.recientes.0.url', '/panel/configuracion')
                ->where('campana.recientes.0.leida', true)
                ->where('campana.recientes.1.leida', false));
    });

    it('distingue los avisos que requieren acción', function () {
        $user = usuario_del_panel();
        notificar_certificado($user);
        $this->travel(1)->minute(); // la más reciente primero
        notificar_vinculacion($user);

        $this->get(route('panel.inicio'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campana.no_leidas', 2)
                ->where('campana.requieren_accion', 1)
                ->where('campana.recientes.0.requiere_accion', true)
                ->where('campana.recientes.1.requiere_accion', false));
    });

    it('sin notificaciones muestra cero', function () {
        usuario_del_panel();

        $this->get(route('panel.inicio'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campana.no_leidas', 0)
                ->count('campana.recientes', 0));
    });

    it('la consulta periódica devuelve lo mismo que el prop compartido', function () {
        $user = usuario_del_panel();
        notificar_vinculacion($user);
        notificar_vinculacion($user);
        $user->notifications()->first()?->markAsRead();

        $this->getJson(route('panel.notificaciones.campana'))
            ->assertSuccessful()
            ->assertExactJson($user->campana())
            ->assertJsonPath('no_leidas', 1)
            ->assertJsonCount(2, 'recientes');
    });

    it('la consulta periódica exige sesión', function () {
        $this->getJson(route('panel.notificaciones.campana'))->assertUnauthorized();
    });

    it('no ve las notificaciones de otros usuarios', function () {
        notificar_vinculacion(usuario_del_panel());
        usuario_del_panel();

        $this->get(route('panel.inicio'))
            ->assertInertia(fn (Assert $page) => $page->where('campana.no_leidas', 0));
    });
});

describe('abrir y marcar como leídas', function () {
    it('abrir un aviso informativo lo marca leído y lleva a su destino', function () {
        $user = usuario_del_panel();
        notificar_certificado($user);
        $notificacion = $user->notifications()->sole();

        $this->post(route('panel.notificaciones.abrir', $notificacion->id))
            ->assertRedirect('/panel/configuracion');

        expect($notificacion->refresh()->read_at)->not->toBeNull();
    });

    it('abrir un aviso que requiere acción lleva a su destino pero sigue sin leer', function () {
        $user = usuario_del_panel();
        notificar_vinculacion($user);
        $notificacion = $user->notifications()->sole();

        $this->post(route('panel.notificaciones.abrir', $notificacion->id))
            ->assertRedirect('/panel/configuracion');

        expect($notificacion->refresh()->read_at)->toBeNull();
    });

    it('abrir la notificación de otro usuario responde 404', function () {
        $otro = usuario_del_panel();
        notificar_vinculacion($otro);
        $ajena = $otro->notifications()->sole();
        usuario_del_panel();

        $this->post(route('panel.notificaciones.abrir', $ajena->id))->assertNotFound();

        expect($ajena->refresh()->read_at)->toBeNull();
    });

    it('nunca redirige a una URL externa guardada en la notificación', function () {
        $user = usuario_del_panel();
        $notificacion = Notificacion::create([
            'id' => Str::uuid()->toString(),
            'type' => 'prueba',
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'data' => ['titulo' => 'x', 'mensaje' => 'x', 'url' => '//malicioso.test'],
        ]);

        $this->post(route('panel.notificaciones.abrir', $notificacion->id))
            ->assertRedirect(route('panel.notificaciones'));
    });

    it('marcar todas como leídas solo afecta al usuario autenticado', function () {
        $otro = usuario_del_panel();
        notificar_certificado($otro);
        $user = usuario_del_panel();
        notificar_certificado($user);
        notificar_certificado($user);

        $this->post(route('panel.notificaciones.marcar-leidas'))->assertRedirect();

        expect($user->unreadNotifications()->count())->toBe(0)
            ->and($otro->unreadNotifications()->count())->toBe(1);
    });

    it('marcar todas como leídas no toca las que requieren acción', function () {
        $user = usuario_del_panel();
        notificar_certificado($user);
        $vinculacion = notificar_vinculacion($user);

        $this->post(route('panel.notificaciones.marcar-leidas'))->assertRedirect();

        expect($user->unreadNotifications()->sole()->data['vinculacion'])->toBe($vinculacion->uuid);
    });
});

describe('resolver la solicitud', function () {
    it('aprobar o rechazar marca leído su aviso para todos los usuarios del contribuyente', function (string $accion) {
        $user = usuario_del_panel();
        $companero = User::factory()->create(['contribuyente_id' => $user->contribuyente_id]);
        $vinculacion = notificar_vinculacion($user);
        $companero->notify(new VinculacionSolicitada($vinculacion, 'POS Andino', 'Comercial Andina S.A.'));
        $otraSolicitud = notificar_vinculacion($user);

        $this->post(route("panel.vinculaciones.{$accion}", $vinculacion->uuid))
            ->assertRedirect(route('panel.configuracion'));

        expect($companero->unreadNotifications()->count())->toBe(0)
            ->and($user->unreadNotifications()->count())->toBe(1)
            ->and($user->unreadNotifications()->sole()->data['vinculacion'])->toBe($otraSolicitud->uuid);
    })->with(['aprobar', 'rechazar']);
});

describe('listado de notificaciones', function () {
    it('lista paginadas las notificaciones del usuario', function () {
        $user = usuario_del_panel();
        foreach (range(1, 21) as $_) {
            notificar_vinculacion($user);
        }

        $this->get(route('panel.notificaciones'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Panel/Notificaciones')
                ->count('notificaciones.data', 20)
                ->where('notificaciones.total', 21)
                ->where('notificaciones.links.0.label', '&laquo; Anterior')
                ->where('notificaciones.data.0.leida', false));
    });

    it('el listado no pisa los datos de la campana', function () {
        notificar_vinculacion(usuario_del_panel());

        $this->get(route('panel.notificaciones'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Panel/Notificaciones')
                ->where('campana.no_leidas', 1)
                ->count('campana.recientes', 1)
                ->count('notificaciones.data', 1));
    });
});

describe('aviso de vinculación solicitada', function () {
    it('el correo nombra al partner y enlaza a Configuración', function () {
        $user = usuario_del_panel();
        $vinculacion = Vinculacion::factory()->create(['contribuyente_id' => $user->contribuyente_id]);

        $correo = (new VinculacionSolicitada($vinculacion, 'POS Andino', 'Comercial Andina S.A.'))->toMail($user);
        $html = (string) $correo->render();

        expect($correo->subject)->toBe('POS Andino solicita emitir comprobantes a tu nombre')
            ->and($html)->toContain('POS Andino')
            ->toContain('Comercial Andina S.A.')
            ->toContain(route('panel.configuracion'))
            ->toContain('Todos los derechos reservados.')
            ->not->toContain('All rights reserved.');
    });
});

describe('poda de notificaciones', function () {
    it('la poda filtra por un read_at indexado', function () {
        expect(Schema::hasIndex('notifications', ['read_at']))->toBeTrue();
    });

    it('borra las leídas hace más de 90 días y conserva el resto', function () {
        $user = usuario_del_panel();
        foreach (range(1, 3) as $_) {
            notificar_vinculacion($user);
        }
        [$vieja, $reciente, $sinLeer] = $user->notifications()->get()->all();
        $vieja->update(['read_at' => now()->subDays(91)]);
        $reciente->update(['read_at' => now()->subDays(89)]);
        $sinLeer->update(['created_at' => now()->subYear()]);

        $this->artisan('model:prune', ['--model' => [Notificacion::class]])->assertSuccessful();

        expect(Notificacion::pluck('id')->all())
            ->toEqualCanonicalizing([$reciente->id, $sinLeer->id]);
    });
});
