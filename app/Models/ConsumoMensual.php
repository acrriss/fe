<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Comprobantes registrados por un contribuyente en un mes calendario: la
 * base de la cuota mensual (plan, sublímite y pool del partner). Cuenta
 * todo registro creado, con cualquier desenlace; un reintento reutiliza el
 * registro y no consume cuota.
 *
 * Es un contador, no una consulta: el COUNT(*) sobre `comprobantes` en
 * cada emisión no escala. Lo incrementa el evento `created` de
 * Comprobante, con un upsert atómico (seguro ante emisiones concurrentes).
 *
 * @property int $id
 * @property int $contribuyente_id
 * @property string $periodo primer día del mes (aaaa-mm-01)
 * @property int $emisiones
 * @property-read Contribuyente|null $contribuyente
 */
class ConsumoMensual extends Model
{
    protected $table = 'consumos_mensuales';

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return BelongsTo<Contribuyente, $this>
     */
    public function contribuyente(): BelongsTo
    {
        return $this->belongsTo(Contribuyente::class);
    }

    public static function registrar(Comprobante $comprobante): void
    {
        if ($comprobante->contribuyente_id === null) {
            return;
        }

        static::query()->upsert(
            [[
                'contribuyente_id' => $comprobante->contribuyente_id,
                'periodo' => self::periodo($comprobante->created_at ?? now()),
                'emisiones' => 1,
            ]],
            ['contribuyente_id', 'periodo'],
            ['emisiones' => DB::raw('consumos_mensuales.emisiones + 1')],
        );
    }

    public static function delContribuyente(Contribuyente $contribuyente, CarbonInterface $mes): int
    {
        $emisiones = static::query()
            ->where('contribuyente_id', $contribuyente->id)
            ->where('periodo', self::periodo($mes))
            ->value('emisiones');

        return is_numeric($emisiones) ? (int) $emisiones : 0;
    }

    /**
     * Suma de sus contribuyentes gestionados actuales (cuota pool).
     */
    public static function delPartner(Partner $partner, CarbonInterface $mes): int
    {
        return (int) static::query()
            ->whereIn('contribuyente_id', $partner->contribuyentes()->select('id'))
            ->where('periodo', self::periodo($mes))
            ->sum('emisiones');
    }

    private static function periodo(CarbonInterface $fecha): string
    {
        return $fecha->copy()->startOfMonth()->toDateString();
    }
}
