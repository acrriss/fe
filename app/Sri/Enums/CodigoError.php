<?php

namespace App\Sri\Enums;

/**
 * Código estable, para máquinas, de los errores de la API que el
 * integrador necesita distinguir sin leer el texto de `message` (que puede
 * cambiar). Viaja en el campo `codigo` del cuerpo del error; es parte del
 * contrato (docs/openapi.yaml): un caso nuevo se agrega, uno existente no
 * se renombra.
 */
enum CodigoError: string
{
    /** Ya existe un comprobante con esa clave de acceso (trae su `id`). */
    case ClaveAccesoRegistrada = 'clave_acceso_registrada';

    /** La petición original con esta Idempotency-Key aún no termina. */
    case IdempotenciaEnCurso = 'idempotencia_en_curso';

    /** La Idempotency-Key ya se usó con otro payload. */
    case IdempotenciaPayloadDistinto = 'idempotencia_payload_distinto';

    /** Otro proceso está emitiendo ese comprobante (p. ej. su job). */
    case EmisionEnCurso = 'emision_en_curso';

    /** El contribuyente no tiene certificado de firma cargado. */
    case CertificadoNoConfigurado = 'certificado_no_configurado';

    /** El estado del comprobante no admite reintento. */
    case EstadoNoReintentable = 'estado_no_reintentable';

    /** Cuota mensual agotada: la del plan o el pool del partner. */
    case CuotaAgotada = 'cuota_agotada';

    /** Sublímite mensual que el partner fijó al gestionado, agotado. */
    case SublimiteAgotado = 'sublimite_agotado';

    /** Límite de peticiones por minuto superado. */
    case LimitePorMinuto = 'limite_por_minuto';

    public function estadoHttp(): int
    {
        return match ($this) {
            self::CuotaAgotada, self::SublimiteAgotado, self::LimitePorMinuto => 429,
            default => 409,
        };
    }
}
