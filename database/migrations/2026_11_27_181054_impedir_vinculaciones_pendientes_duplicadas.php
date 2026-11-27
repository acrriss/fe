<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una sola solicitud pendiente por partner y contribuyente, garantizada
 * por la BD: dos solicitudes simultáneas ya no crean dos pendientes ni
 * notifican dos veces al dueño.
 *
 * MySQL no tiene índices parciales: `marca_pendiente` es una columna generada
 * que vale 1 solo mientras la solicitud está pendiente y NULL después, y
 * un índice único admite varios NULL. Así las resueltas (aprobadas o
 * rechazadas) del mismo par no chocan entre sí.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->depurarPendientesDuplicadas();

        Schema::table('vinculaciones', function (Blueprint $table) {
            $table->boolean('marca_pendiente')
                ->nullable()
                ->virtualAs("CASE WHEN estado = 'pendiente' THEN 1 END");

            $table->unique(['partner_id', 'contribuyente_id', 'marca_pendiente'], 'vinculaciones_una_pendiente_unique');
        });
    }

    public function down(): void
    {
        // MySQL descarta el índice implícito de la FK partner_id cuando el
        // único la cubre: hay que reponerlo antes de borrar el único (si
        // un rollback anterior ya lo repuso, sigue ahí)
        $reponerIndicePartner = ! Schema::hasIndex('vinculaciones', ['partner_id']);

        Schema::table('vinculaciones', function (Blueprint $table) use ($reponerIndicePartner) {
            if ($reponerIndicePartner) {
                $table->index('partner_id');
            }
            $table->dropUnique('vinculaciones_una_pendiente_unique');
            $table->dropColumn('marca_pendiente');
        });
    }

    /**
     * Si la carrera ya ocurrió, quedan solicitudes idénticas: se conserva
     * la más antigua de cada par (la que el partner recibió primero) y se
     * borran las demás, que nunca fueron resueltas.
     */
    private function depurarPendientesDuplicadas(): void
    {
        $duplicadas = DB::table('vinculaciones')
            ->where('estado', 'pendiente')
            ->select('partner_id', 'contribuyente_id', DB::raw('MIN(id) as conservar'))
            ->groupBy('partner_id', 'contribuyente_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicadas as $grupo) {
            DB::table('vinculaciones')
                ->where('estado', 'pendiente')
                ->where('partner_id', $grupo->partner_id)
                ->where('contribuyente_id', $grupo->contribuyente_id)
                ->where('id', '!=', $grupo->conservar)
                ->delete();
        }
    }
};
