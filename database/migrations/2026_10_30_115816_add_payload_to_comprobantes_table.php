<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payload validado del comprobante, cifrado (cast `encrypted:array`), para
 * que una emisión interrumpida (job perdido, worker o proceso muerto) pueda
 * retomarse desde la base de datos: la cola es solo transporte. Vive solo
 * mientras el registro está pendiente; al alcanzar cualquier otro estado
 * se borra (el XML firmado pasa a ser la fuente de verdad).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->longText('payload')->nullable()->after('presentacion');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropColumn('payload');
        });
    }
};
