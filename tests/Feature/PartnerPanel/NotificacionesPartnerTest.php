<?php

use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\User;
use App\Models\Vinculacion;
use App\Notifications\VinculacionResuelta;
use App\Notifications\VinculacionSolicitada;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Partner autenticado en su panel (guard partner-web) con un aviso de
 * vinculación aprobada.
 */
function partner_con_aviso(): Partner
{
    $partner = Partner::factory()->create(['email' => 'pos@ejemplo.test', 'password' => 'secreto-123']);
    $vinculacion = Vinculacion::factory()->aprobada()->create(['partner_id' => $partner->id]);
    $partner->notify(new VinculacionResuelta($vinculacion, 'Comercial Andina S.A.', '0992479248001'));
    test()->actingAs($partner, 'partner-web');

    return $partner;
}

it('la campana del panel de partner muestra sus notificaciones', function () {
    partner_con_aviso();

    $this->get(route('partner.inicio'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('campana.no_leidas', 1)
            ->where('campana.recientes.0.titulo', 'Vinculación aprobada')
            ->where('campana.recientes.0.url', '/partner/vinculaciones'));

    $this->getJson(route('partner.notificaciones.campana'))
        ->assertSuccessful()
        ->assertJsonPath('no_leidas', 1);
});

it('con ambas sesiones abiertas, cada panel muestra solo las suyas', function () {
    partner_con_aviso();
    $contribuyente = Contribuyente::factory()->create();
    $usuario = User::factory()->create(['contribuyente_id' => $contribuyente->id]);
    $usuario->notify(new VinculacionSolicitada(Vinculacion::factory()->create(), 'POS Andino', 'X'));
    $usuario->notify(new VinculacionSolicitada(Vinculacion::factory()->create(), 'POS Andino', 'X'));
    $this->actingAs($usuario, 'web');

    // primero el panel de contribuyentes: en un test la app persiste entre
    // peticiones y `auth:partner-web` deja ese guard como el por defecto
    $this->get(route('panel.inicio'))
        ->assertInertia(fn (Assert $page) => $page->where('campana.no_leidas', 2));
    $this->get(route('partner.inicio'))
        ->assertInertia(fn (Assert $page) => $page->where('campana.no_leidas', 1));
});

it('abrir una notificación la marca leída y lleva a sus vinculaciones', function () {
    $partner = partner_con_aviso();
    $notificacion = $partner->notifications()->sole();

    $this->post(route('partner.notificaciones.abrir', $notificacion->id))
        ->assertRedirect('/partner/vinculaciones');

    expect($notificacion->refresh()->read_at)->not->toBeNull();
});

it('no puede abrir notificaciones de un usuario del panel de contribuyentes', function () {
    partner_con_aviso();
    $usuario = User::factory()->create(['contribuyente_id' => Contribuyente::factory()->create()->id]);
    $usuario->notify(new VinculacionSolicitada(Vinculacion::factory()->create(), 'POS Andino', 'X'));
    $ajena = $usuario->notifications()->sole();

    $this->post(route('partner.notificaciones.abrir', $ajena->id))->assertNotFound();

    expect($ajena->refresh()->read_at)->toBeNull();
});

it('lista sus notificaciones y las marca todas como leídas', function () {
    $partner = partner_con_aviso();

    $this->get(route('partner.notificaciones'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PartnerPanel/Notificaciones')
            ->count('notificaciones.data', 1));

    $this->post(route('partner.notificaciones.marcar-leidas'))->assertRedirect();

    expect($partner->unreadNotifications()->count())->toBe(0);
});

it('las rutas de notificaciones del partner exigen su sesión', function () {
    $this->getJson(route('partner.notificaciones.campana'))->assertUnauthorized();
});
