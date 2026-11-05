<?php

use App\Models\WebhookEntrega;
use Illuminate\Support\Facades\Schema;

/*
 * El registro de entregas crece al ritmo de las emisiones (≥2M al mes):
 * se conserva sri.webhooks.retencion_dias y luego se poda a diario.
 */

it('model:prune borra solo las entregas fuera de la retención', function () {
    $vieja = WebhookEntrega::factory()->create(['created_at' => now()->subDays(31)]);
    $reciente = WebhookEntrega::factory()->create(['created_at' => now()->subDays(29)]);

    $this->artisan('model:prune', ['--model' => WebhookEntrega::class])->assertSuccessful();

    expect(WebhookEntrega::find($vieja->id))->toBeNull()
        ->and(WebhookEntrega::find($reciente->id))->not->toBeNull();
});

it('la retención es configurable', function () {
    config()->set('sri.webhooks.retencion_dias', 7);
    WebhookEntrega::factory()->create(['created_at' => now()->subDays(8)]);

    $this->artisan('model:prune', ['--model' => WebhookEntrega::class])->assertSuccessful();

    expect(WebhookEntrega::count())->toBe(0);
});

it('la poda usa un índice por created_at', function () {
    expect(collect(Schema::getIndexes('webhook_entregas'))->pluck('columns'))
        ->toContain(['created_at']);
});
