<?php

namespace App\Sri\Enums;

use App\Sri\Data\ComprobanteData;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Data\GuiaRemision\GuiaRemisionData;
use App\Sri\Data\Liquidacion\LiquidacionCompraData;
use App\Sri\Data\NotaCredito\NotaCreditoData;
use App\Sri\Data\NotaDebito\NotaDebitoData;
use App\Sri\Data\Retencion\ComprobanteRetencionData;

/**
 * Tipo de comprobante electrónico según la ficha técnica del SRI (tabla 3).
 * El valor del case es el `codDoc` que viaja en la clave de acceso y el XML.
 *
 * El legado aceptaba el codDoc del payload (y los ejemplos lo traían mal);
 * en el nuevo dominio el codDoc SIEMPRE se deriva de este enum.
 */
enum TipoComprobante: string
{
    case Factura = '01';
    case LiquidacionCompra = '03';
    case NotaCredito = '04';
    case NotaDebito = '05';
    case GuiaRemision = '06';
    case ComprobanteRetencion = '07';

    /**
     * Nombre del elemento raíz del XML (y de la clave del payload legado).
     */
    public function rootElement(): string
    {
        return match ($this) {
            self::Factura => 'factura',
            self::LiquidacionCompra => 'liquidacionCompra',
            self::NotaCredito => 'notaCredito',
            self::NotaDebito => 'notaDebito',
            self::GuiaRemision => 'guiaRemision',
            self::ComprobanteRetencion => 'comprobanteRetencion',
        };
    }

    /**
     * DTO tipado que representa a este tipo de comprobante.
     *
     * @return class-string<ComprobanteData>
     */
    public function dataClass(): string
    {
        return match ($this) {
            self::Factura => FacturaData::class,
            self::LiquidacionCompra => LiquidacionCompraData::class,
            self::NotaCredito => NotaCreditoData::class,
            self::NotaDebito => NotaDebitoData::class,
            self::GuiaRemision => GuiaRemisionData::class,
            self::ComprobanteRetencion => ComprobanteRetencionData::class,
        };
    }

    public static function fromRootElement(string $rootElement): self
    {
        foreach (self::cases() as $tipo) {
            if ($tipo->rootElement() === $rootElement) {
                return $tipo;
            }
        }

        throw new \ValueError("Tipo de comprobante desconocido: {$rootElement}");
    }

    /**
     * Versión del esquema XML que espera el SRI para cada tipo (según la
     * ficha técnica: factura/notaCredito/liquidación en 1.1.0; el resto
     * en 1.0.0).
     */
    public function versionEsquema(): string
    {
        return match ($this) {
            self::Factura, self::NotaCredito, self::LiquidacionCompra => '1.1.0',
            self::NotaDebito, self::GuiaRemision, self::ComprobanteRetencion => '1.0.0',
        };
    }

    /**
     * Retenciones, notas de crédito y notas de débito solo se anulan si el
     * receptor acepta en 5 días hábiles; el resto se anula al solicitarlo
     * (Res. NAC-DGERCGC25-00000014, Art. 4).
     */
    public function anulacionRequiereAceptacion(): bool
    {
        return match ($this) {
            self::ComprobanteRetencion, self::NotaCredito, self::NotaDebito => true,
            self::Factura, self::LiquidacionCompra, self::GuiaRemision => false,
        };
    }

    /**
     * Nombre del documento tal como se muestra en el RIDE.
     */
    public function etiqueta(): string
    {
        return match ($this) {
            self::Factura => 'FACTURA',
            self::LiquidacionCompra => 'LIQUIDACIÓN DE COMPRA',
            self::NotaCredito => 'NOTA DE CRÉDITO',
            self::NotaDebito => 'NOTA DE DÉBITO',
            self::GuiaRemision => 'GUÍA DE REMISIÓN',
            self::ComprobanteRetencion => 'COMPROBANTE DE RETENCIÓN',
        };
    }
}
