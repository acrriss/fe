<?php

use App\Jobs\ConciliarAnulacionesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Aviso por webhook de certificados de firma próximos a vencer (§11).
// Diario: cada umbral (30/7/1 días) dispara una sola vez por certificado.
Schedule::command('webhooks:certificados-por-vencer')->dailyAt('08:00');

// Reconciliador: retoma emisiones pendientes y reconsultas de RECIBIDOS
// (§5.12) que se hayan perdido en la cola.
Schedule::command('comprobantes:reconciliar')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Conciliación de las anulaciones en curso con la consulta de validez del
// SRI (§8). Una factura anulada en SRI en Línea se refleja al instante,
// así que cada 15 minutos basta para avisar al integrador a tiempo.
Schedule::job(new ConciliarAnulacionesJob)->everyFifteenMinutes();

// Poda de modelos Prunable: claves de idempotencia expiradas
// (ClaveIdempotencia, §11) y notificaciones leídas hace más de 90 días
// (Notificacion).
Schedule::command('model:prune')->daily();
