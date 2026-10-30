<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consumo de cuota por contribuyente y mes: cuántos comprobantes registró.
 * Reemplaza el COUNT(*) sobre `comprobantes` que se ejecutaba en CADA
 * emisión (a fin de mes, ~2M filas para un contribuyente grande) por una
 * lectura de una fila. Lo mantiene el evento `created` de Comprobante.
 *
 * Se rellena con lo ya emitido, para que la cuota del mes en curso no se
 * reinicie al desplegar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consumos_mensuales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contribuyente_id')->constrained('contribuyentes')->cascadeOnDelete();
            // primer día del mes (aaaa-mm-01), en la zona horaria de la app
            $table->date('periodo');
            $table->unsignedInteger('emisiones')->default(0);

            $table->unique(['contribuyente_id', 'periodo']);
        });

        $consumos = [];

        DB::table('comprobantes')
            ->whereNotNull('contribuyente_id')
            ->whereNotNull('created_at')
            ->select(['id', 'contribuyente_id', 'created_at'])
            ->chunkById(1000, function ($comprobantes) use (&$consumos): void {
                foreach ($comprobantes as $comprobante) {
                    $periodo = substr((string) $comprobante->created_at, 0, 7).'-01';
                    $consumos[$comprobante->contribuyente_id][$periodo] = ($consumos[$comprobante->contribuyente_id][$periodo] ?? 0) + 1;
                }
            });

        foreach ($consumos as $contribuyenteId => $periodos) {
            foreach ($periodos as $periodo => $emisiones) {
                DB::table('consumos_mensuales')->insert([
                    'contribuyente_id' => $contribuyenteId,
                    'periodo' => $periodo,
                    'emisiones' => $emisiones,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('consumos_mensuales');
    }
};
