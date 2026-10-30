<?php

namespace App\Sri\Registro;

use App\Models\Comprobante;
use App\Sri\Contracts\SriGateway;
use App\Sri\Enums\EstadoComprobante;
use App\Sri\ValueObjects\ClaveAcceso;

/**
 * Consulta UNA vez la autorización de un comprobante que quedó RECIBIDO y,
 * si el SRI ya lo resolvió, persiste el resultado. La espera entre
 * consultas la decide quien lo invoca (ReconsultarAutorizacionJob), no
 * esta clase: así ningún worker queda dormido esperando al SRI (§7.4).
 */
final class ResolverAutorizacionPendiente
{
    public function __construct(
        private readonly SriGateway $gateway,
        private readonly RegistroDeEmision $registroDeEmision,
    ) {}

    /**
     * @return bool false si el SRI sigue procesándolo (conviene volver a
     *              consultar); true si ya no queda nada pendiente
     */
    public function __invoke(Comprobante $registro): bool
    {
        // otra vía ya lo resolvió (consulta anterior, entrega duplicada)
        if ($registro->estado !== EstadoComprobante::Recibido || $registro->clave_acceso === null) {
            return true;
        }

        $respuesta = $this->gateway->autorizar(
            ClaveAcceso::fromString($registro->clave_acceso),
            $registro->ambiente,
        );

        if ($respuesta->enProcesamiento()) {
            return false;
        }

        $this->registroDeEmision->resolverAutorizacion($registro, $respuesta);

        return true;
    }
}
