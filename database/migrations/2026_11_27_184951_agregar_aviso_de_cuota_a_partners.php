<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Último umbral de consumo de la cuota pool avisado al partner y en qué
 * mes (mismo mecanismo que en contribuyentes: un aviso por umbral y mes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->char('cuota_avisada_periodo', 7)->nullable(); // aaaa-mm
            $table->unsignedTinyInteger('cuota_avisada_umbral')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->dropColumn(['cuota_avisada_periodo', 'cuota_avisada_umbral']);
        });
    }
};
