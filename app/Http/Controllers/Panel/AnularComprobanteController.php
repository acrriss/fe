<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolverContribuyente;
use App\Models\Comprobante;
use App\Sri\Anulacion\SolicitarAnulacion;
use App\Sri\Enums\EstadoAnulacion;
use App\Sri\Exceptions\AnulacionNoPermitida;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Aviso de anulación desde el panel: el mismo caso de uso que la API
 * (SolicitarAnulacion), así que el integrador recibe los mismos webhooks
 * (comprobante.anulacion_solicitada y el desenlace) aunque la anulación
 * no la haya pedido él.
 */
class AnularComprobanteController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, SolicitarAnulacion $solicitar): RedirectResponse
    {
        $contribuyente = ResolverContribuyente::de($request)
            ?? abort(403, 'El usuario no pertenece a ningún contribuyente.');

        // aislamiento entre contribuyentes: un id ajeno "no existe"
        abort_unless($comprobante->contribuyente_id === $contribuyente->id, 404);

        try {
            $comprobante = $solicitar($comprobante);
        } catch (AnulacionNoPermitida $excepcion) {
            return back()->withErrors(['anulacion' => $excepcion->getMessage()]);
        }

        return back()->with('exito', match ($comprobante->anulacion) {
            EstadoAnulacion::Anulado => "Comprobante {$comprobante->secuencial} anulado en el SRI.",
            EstadoAnulacion::PendienteDeAnular => "El SRI espera que el receptor acepte la anulación del comprobante {$comprobante->secuencial} (tiene 5 días hábiles).",
            default => "Anulación del comprobante {$comprobante->secuencial} registrada. Si aún no lo hiciste, anúlalo en SRI en Línea (Facturación Electrónica → Anulación de comprobantes): te avisaremos cuando el SRI lo refleje.",
        });
    }
}
