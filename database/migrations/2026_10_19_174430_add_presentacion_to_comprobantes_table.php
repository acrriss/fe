<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos que el RIDE imprime y el XML no lleva, guardados al emitir: el RIDE
 * se regenera desde el XML y sin esto se perderían. Hoy solo el nombre que
 * el emisor da a cada forma de pago (`{"pagos": [{formaPago, total,
 * descripcion}]}`); un dato de presentación nuevo es una clave más, no otra
 * columna. null = el integrador no envió ninguno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->json('presentacion')->nullable()->after('metadata');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropColumn('presentacion');
        });
    }
};
