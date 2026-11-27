<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Último umbral de consumo de cuota avisado y en qué mes: así cada umbral
 * (80 %, 100 %) se avisa una sola vez por mes, incluso con emisiones
 * simultáneas (se actualiza con un UPDATE condicional).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->char('cuota_avisada_periodo', 7)->nullable(); // aaaa-mm
            $table->unsignedTinyInteger('cuota_avisada_umbral')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->dropColumn(['cuota_avisada_periodo', 'cuota_avisada_umbral']);
        });
    }
};
