<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La poda diaria del registro de entregas (model:prune, retención
 * sri.webhooks.retencion_dias) borra por antigüedad: con ≥2M entregas al
 * mes, sin este índice recorrería la tabla entera cada día.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_entregas', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_entregas', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });
    }
};
