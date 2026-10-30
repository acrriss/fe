<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Aviso por webhook de certificados de firma próximos a vencer (§11).
// Diario: cada umbral (30/7/1 días) dispara una sola vez por certificado.
Schedule::command('webhooks:certificados-por-vencer')->dailyAt('08:00');

// Reconciliador de comprobantes RECIBIDOS que el SRI aún no resuelve
// (§5.12): recupera reconsultas que se hayan perdido en la cola.
Schedule::command('comprobantes:reconsultar-recibidos')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Poda de claves de idempotencia expiradas (ClaveIdempotencia, §11).
Schedule::command('model:prune')->daily();
