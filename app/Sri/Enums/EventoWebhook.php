<?php

namespace App\Sri\Enums;

use App\Models\Partner;
use Illuminate\Database\Eloquent\Model;

/**
 * Eventos que el servicio notifica por webhook (§11). Los de comprobante
 * se disparan al alcanzar un estado final; los de anulación, cuando la
 * conciliación con el SRI resuelve una anulación en curso;
 * certificado.por_vencer lo publica un comando programado en umbrales de
 * vencimiento; los de vinculación, cuando el dueño de la cuenta resuelve
 * la solicitud de un partner; cuota.por_agotarse, cuando el consumo de
 * la cuota pool cruza un umbral, y cuota.sublimite_por_agotarse, cuando
 * un contribuyente gestionado cruza un umbral del sublímite que le fijó
 * su partner (estos solo los reciben endpoints de partner).
 */
enum EventoWebhook: string
{
    case ComprobanteAutorizado = 'comprobante.autorizado';
    case ComprobanteDevuelto = 'comprobante.devuelto';
    case ComprobanteNoAutorizado = 'comprobante.no_autorizado';
    case ComprobanteFallido = 'comprobante.fallido';
    case AnulacionSolicitada = 'comprobante.anulacion_solicitada';
    case ComprobanteAnulado = 'comprobante.anulado';
    case AnulacionSinEfecto = 'comprobante.anulacion_sin_efecto';
    case AnulacionVencida = 'comprobante.anulacion_vencida';
    case CertificadoPorVencer = 'certificado.por_vencer';
    case VinculacionAprobada = 'vinculacion.aprobada';
    case VinculacionRechazada = 'vinculacion.rechazada';
    case CuotaPorAgotarse = 'cuota.por_agotarse';
    case SublimitePorAgotarse = 'cuota.sublimite_por_agotarse';

    /**
     * Evento que corresponde a un estado final de emisión (null para los
     * estados no finales o intermedios, que no se notifican).
     */
    public static function porEstado(EstadoComprobante $estado): ?self
    {
        return match ($estado) {
            EstadoComprobante::Autorizado => self::ComprobanteAutorizado,
            EstadoComprobante::Devuelto => self::ComprobanteDevuelto,
            EstadoComprobante::NoAutorizado => self::ComprobanteNoAutorizado,
            EstadoComprobante::Fallido => self::ComprobanteFallido,
            default => null,
        };
    }

    /**
     * Evento que corresponde a un estado de la anulación. La solicitud se
     * notifica porque puede venir del panel y no del integrador; el paso a
     * pendiente de anular no se notifica.
     */
    public static function porAnulacion(EstadoAnulacion $anulacion): ?self
    {
        return match ($anulacion) {
            EstadoAnulacion::Solicitada => self::AnulacionSolicitada,
            EstadoAnulacion::Anulado => self::ComprobanteAnulado,
            EstadoAnulacion::SinEfecto => self::AnulacionSinEfecto,
            EstadoAnulacion::Vencida => self::AnulacionVencida,
            default => null,
        };
    }

    /**
     * Eventos que solo recibe un partner: un endpoint de contribuyente no
     * puede suscribirse a ellos porque nunca se le entregarían.
     */
    public function soloParaPartners(): bool
    {
        return in_array($this, [
            self::VinculacionAprobada,
            self::VinculacionRechazada,
            self::CuotaPorAgotarse,
            self::SublimitePorAgotarse,
        ], true);
    }

    /**
     * Eventos a los que puede suscribirse un endpoint de este suscriptor.
     *
     * @return list<string>
     */
    public static function valoresPara(Model $suscriptor): array
    {
        $admitidos = array_filter(
            self::cases(),
            fn (self $evento): bool => $suscriptor instanceof Partner || ! $evento->soloParaPartners(),
        );

        return array_values(array_map(fn (self $evento): string => $evento->value, $admitidos));
    }

    /**
     * @return array<int, string>
     */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
