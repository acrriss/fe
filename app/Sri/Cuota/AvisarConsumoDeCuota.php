<?php

namespace App\Sri\Cuota;

use App\Models\Contribuyente;
use App\Notifications\CuotaPorAgotarse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Tras registrar una emisión, avisa a los usuarios de un contribuyente
 * directo cuando su consumo del mes cruza un umbral de la cuota del plan
 * (80 % y 100 % por defecto). Al 100 % la siguiente emisión responde 429:
 * el aviso al 80 % deja margen para cambiar de plan.
 *
 * Cada umbral se avisa una sola vez por mes. El UPDATE condicional sobre
 * `cuota_avisada_*` lo garantiza aun con emisiones simultáneas: solo la
 * petición que logra subir el umbral avisado notifica.
 *
 * Un contribuyente gestionado consume la cuota pool de su partner (y el
 * sublímite que el partner le fija): ese aviso corresponde al partner,
 * no a los usuarios del contribuyente.
 */
class AvisarConsumoDeCuota
{
    public function __invoke(Contribuyente $contribuyente): void
    {
        $plan = $contribuyente->partner_id === null ? $contribuyente->plan : null;

        if ($plan === null || $plan->cuota_mensual <= 0) {
            return;
        }

        $cuota = $plan->cuota_mensual;

        $emisiones = $contribuyente->emisionesDelMes();
        $umbral = $this->umbralAlcanzado(intdiv($emisiones * 100, $cuota));

        if ($umbral === null || ! $this->registrarAviso($contribuyente, $umbral)) {
            return;
        }

        Notification::send(
            $contribuyente->destinatariosDeNotificaciones(),
            new CuotaPorAgotarse($umbral, $emisiones, $cuota, $plan->nombre),
        );
    }

    /**
     * El mayor umbral configurado que el porcentaje consumido ya alcanzó.
     */
    private function umbralAlcanzado(int $porcentaje): ?int
    {
        $alcanzados = array_filter(
            config()->array('sri.cuota.umbrales_aviso', [80, 100]),
            fn (mixed $umbral): bool => is_int($umbral) && $porcentaje >= $umbral,
        );

        return $alcanzados === [] ? null : max($alcanzados);
    }

    /**
     * Sube el umbral avisado del mes si todavía no llegaba a este. Devuelve
     * si esta petición fue la que lo subió.
     */
    private function registrarAviso(Contribuyente $contribuyente, int $umbral): bool
    {
        $periodo = now()->format('Y-m');

        $actualizados = Contribuyente::query()
            ->whereKey($contribuyente->id)
            ->where(function (Builder $query) use ($periodo, $umbral): void {
                $query->whereNull('cuota_avisada_periodo')
                    ->orWhere('cuota_avisada_periodo', '!=', $periodo)
                    ->orWhereNull('cuota_avisada_umbral')
                    ->orWhere('cuota_avisada_umbral', '<', $umbral);
            })
            ->update([
                'cuota_avisada_periodo' => $periodo,
                'cuota_avisada_umbral' => $umbral,
            ]);

        return $actualizados === 1;
    }
}
