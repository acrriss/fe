<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices alineados con las consultas reales sobre tablas que crecen ~2M
 * filas al mes por contribuyente grande:
 *
 *  - comprobantes (contribuyente_id, estado, id): listado filtrado por
 *    estado (más recientes primero) y totales del panel, sin ordenar ni
 *    leer filas. El listado sin filtro ya lo cubre el índice de la FK
 *    contribuyente_id (+ id).
 *  - comprobantes (estado, updated_at): el reconciliador busca pendientes y
 *    recibidos por antigüedad; reemplaza al índice simple de `estado`.
 *  - claves_idempotencia (created_at): la poda diaria (model:prune) borra
 *    por antigüedad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->index(['contribuyente_id', 'estado', 'id']);
            $table->index(['estado', 'updated_at']);
            $table->dropIndex(['estado']);
        });

        Schema::table('claves_idempotencia', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('claves_idempotencia', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->index('estado');
            $table->dropIndex(['estado', 'updated_at']);
            $table->dropIndex(['contribuyente_id', 'estado', 'id']);
        });
    }
};
