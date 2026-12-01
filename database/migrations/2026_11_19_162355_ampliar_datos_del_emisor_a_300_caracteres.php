<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La ficha técnica admite hasta 300 caracteres en razonSocial,
 * nombreComercial y dirMatriz (infoTributaria). Con VARCHAR(255), un
 * negocio con un nombre largo no podía darse de alta ni emitir: MySQL
 * rechazaba el valor aunque la validación lo aceptara.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->string('razon_social', 300)->change();
            $table->string('nombre_comercial', 300)->nullable()->change();
            $table->string('dir_matriz', 300)->nullable()->change();
        });

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->string('razon_social', 300)->change();
        });
    }

    public function down(): void
    {
        Schema::table('contribuyentes', function (Blueprint $table) {
            $table->string('razon_social')->change();
            $table->string('nombre_comercial')->nullable()->change();
            $table->string('dir_matriz')->nullable()->change();
        });

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->string('razon_social')->change();
        });
    }
};
