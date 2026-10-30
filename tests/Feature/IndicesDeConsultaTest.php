<?php

use Illuminate\Support\Facades\Schema;

/*
 * Índices alineados con las consultas que crecen con el volumen (~2M
 * comprobantes al mes por contribuyente grande).
 */
it('comprobantes tiene los índices de las consultas frecuentes', function (array $columnas) {
    $indices = collect(Schema::getIndexes('comprobantes'))->pluck('columns');

    expect($indices)->toContain($columnas);
})->with([
    'listado y totales por estado' => [['contribuyente_id', 'estado', 'id']],
    'reconciliador por antigüedad' => [['estado', 'updated_at']],
    'reconciliación por external_id' => [['contribuyente_id', 'external_id']],
]);

it('la poda de claves de idempotencia usa un índice por created_at', function () {
    expect(collect(Schema::getIndexes('claves_idempotencia'))->pluck('columns'))
        ->toContain(['created_at']);
});
