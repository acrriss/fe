<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Último umbral del sublímite (limite_mensual) avisado al partner, en qué
 * mes y sobre qué valor del sublímite. Son columnas propias, distintas de
 * `cuota_avisada_*` (cuota del plan del contribuyente directo): el mismo
 * contribuyente puede pasar de directo a gestionado a mitad de mes.
 *
 * `sublimite_avisado_sobre` guarda el sublímite vigente al avisar: si el
 * partner lo cambia, los umbrales se vuelven a avisar sobre el nuevo valor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->char('sublimite_avisado_periodo', 7)->nullable(); // aaaa-mm
            $table->unsignedTinyInteger('sublimite_avisado_umbral')->nullable();
            $table->unsignedInteger('sublimite_avisado_sobre')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->dropColumn(['sublimite_avisado_periodo', 'sublimite_avisado_umbral', 'sublimite_avisado_sobre']);
        });
    }
};
