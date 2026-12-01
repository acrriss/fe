<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de comprobantes autorizados (EstadoAnulacion). El índice
 * sirve al job de conciliación, que solo busca las anulaciones en curso:
 * son pocas frente al total de comprobantes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->string('anulacion')->nullable()->index()->after('autorizado_en');
            $table->dateTime('anulado_en')->nullable()->after('anulacion');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropIndex(['anulacion']);
            $table->dropColumn(['anulacion', 'anulado_en']);
        });
    }
};
