<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuota vigente cuando se dio el último aviso de consumo: la del plan del
 * contribuyente directo o la cuota pool del partner. Si cambia a mitad de
 * mes (cambio de plan, ampliación del pool), los umbrales se vuelven a
 * avisar sobre la cuota nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['contribuyentes', 'partners'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->unsignedInteger('cuota_avisada_sobre')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['contribuyentes', 'partners'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn('cuota_avisada_sobre');
            });
        }
    }
};
