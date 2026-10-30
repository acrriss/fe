<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobante que registró la petición original de una Idempotency-Key
 * (§11). Si esa petición no llegó a responder (5xx, proceso muerto), el
 * reintento con la misma clave retoma ESE comprobante en vez de crear otro
 * con el mismo secuencial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claves_idempotencia', function (Blueprint $table) {
            $table->foreignId('comprobante_id')->nullable()->after('contribuyente_id')
                ->constrained('comprobantes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('claves_idempotencia', function (Blueprint $table) {
            $table->dropConstrainedForeignId('comprobante_id');
        });
    }
};
