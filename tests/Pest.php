<?php

use App\Models\Comprobante;
use App\Models\Contribuyente;
use App\Models\Partner;
use App\Models\User;
use App\Sri\Actions\ConstruirXml;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Enums\TipoComprobante;
use App\Sri\ValueObjects\CertificadoFirma;
use App\Sri\ValueObjects\ClaveAcceso;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Los tests de Feature usan el TestCase de Laravel (app booteada); los de
| Unit son PHPUnit puro. Los payloads de comprobantes de prueba viven en
| tests/Payloads.php (un builder por tipo).
|
*/

require_once __DIR__.'/Payloads.php';

pest()->extend(TestCase::class)
    ->use(LazilyRefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Contenido binario del certificado .p12 de prueba (clave: clave-prueba).
 */
function p12_de_prueba(bool $legacy = false): string
{
    $archivo = $legacy ? 'certificado-prueba-legacy.p12' : 'certificado-prueba.p12';

    return file_get_contents(dirname(__DIR__)."/tests/Fixtures/{$archivo}");
}

/**
 * Imagen binaria de prueba de un color sólido (opaco), para el logo.
 *
 * @param  'png'|'jpeg'|'webp'|'gif'  $tipo
 */
function imagen_de_prueba(int $ancho = 400, int $alto = 200, string $tipo = 'png'): string
{
    $imagen = imagecreatetruecolor($ancho, $alto);
    imagefill($imagen, 0, 0, (int) imagecolorallocate($imagen, 200, 30, 30));

    ob_start();
    match ($tipo) {
        'png' => imagepng($imagen),
        'jpeg' => imagejpeg($imagen),
        'webp' => imagewebp($imagen),
        'gif' => imagegif($imagen),
    };

    return (string) ob_get_clean();
}

/**
 * El certificado de prueba como value object listo para firmar.
 */
function certificado_de_prueba(string $clave = 'clave-prueba'): CertificadoFirma
{
    return CertificadoFirma::desdeBase64(base64_encode(p12_de_prueba()), $clave);
}

/**
 * Crea un contribuyente (con certificado por defecto) con un usuario
 * autenticado vía Sanctum, y lo devuelve.
 */
function actuar_como_contribuyente(bool $conCertificado = true, array $atributos = []): Contribuyente
{
    $factory = Contribuyente::factory();

    if ($conCertificado) {
        $factory = $factory->conCertificado();
    }

    // por defecto, el RUC de los payloads de prueba: así coinciden con el
    // contribuyente autenticado
    $contribuyente = $factory->create($atributos + ['ruc' => RUC_PRUEBA]);

    Sanctum::actingAs(
        User::factory()->create(['contribuyente_id' => $contribuyente->id]),
    );

    return $contribuyente;
}

/**
 * Crea un partner autenticado vía Sanctum (plano de gestión y on-behalf)
 * y lo devuelve.
 */
function actuar_como_partner(array $atributos = []): Partner
{
    $partner = Partner::factory()->create($atributos);

    Sanctum::actingAs($partner);

    return $partner;
}

/**
 * Contribuyente gestionado por el partner (con certificado y, por defecto,
 * el RUC de los payloads de prueba, como actuar_como_contribuyente()).
 */
function contribuyente_gestionado(Partner $partner, array $atributos = []): Contribuyente
{
    return Contribuyente::factory()
        ->conCertificado()
        ->create($atributos + ['ruc' => RUC_PRUEBA, 'partner_id' => $partner->id]);
}

/**
 * Registro pendiente de un contribuyente con certificado, con el payload
 * (cifrado) que la emisión asíncrona lee del registro.
 */
function registro_pendiente(string $tipo = 'factura'): Comprobante
{
    return Comprobante::factory()
        ->for(Contribuyente::factory()->conCertificado(), 'contribuyente')
        ->create([
            'tipo' => TipoComprobante::fromRootElement($tipo),
            'payload' => payload_comprobante($tipo),
        ]);
}

/**
 * Comprobante RECIBIDO con su XML firmado ya guardado, como lo deja la
 * emisión cuando el SRI no alcanzó a resolver (requiere Storage::fake()).
 *
 * @param  array<string, mixed>  $atributos
 */
function comprobante_recibido(array $atributos = []): Comprobante
{
    $registro = Comprobante::factory()->recibido()->create($atributos);
    Storage::put($path = "comprobantes/{$registro->clave_acceso}.xml", '<factura>firmada</factura>');
    $registro->update(['xml_path' => $path]);

    return $registro;
}

/**
 * Crea un comprobante autorizado del contribuyente dado cuyo XML firmado es
 * el del comprobante de prueba del tipo indicado (con la clave de acceso
 * del registro), ya guardado en el disco (requiere Storage::fake()). Base
 * común de las descargas de RIDE y XML.
 */
function comprobante_autorizado_con_xml(Contribuyente $contribuyente, string $tipo): Comprobante
{
    $registro = Comprobante::factory()->autorizado()->create([
        'tipo' => TipoComprobante::fromRootElement($tipo),
        'contribuyente_id' => $contribuyente->id,
    ]);

    $comprobante = comprobante_de_prueba($tipo);
    $comprobante->infoTributaria->claveAcceso = ClaveAcceso::fromString($registro->clave_acceso);

    Storage::put($path = "comprobantes/{$registro->clave_acceso}.xml", ConstruirXml::render($comprobante));
    $registro->update(['xml_path' => $path]);

    return $registro;
}

/**
 * Factura autorizada del contribuyente dado cuyo XML guardado es el del
 * payload indicado (requiere Storage::fake()). Sirve para las reglas que
 * dependen del comprador de la factura: anulación y nota de crédito a
 * consumidor final.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $atributos
 */
function factura_autorizada(Contribuyente $contribuyente, array $payload, array $atributos = []): Comprobante
{
    // los atributos van como estado previo: autorizado() arma la clave de
    // acceso con el secuencial y la fecha que ya tenga el registro
    $registro = Comprobante::factory()
        ->state(['contribuyente_id' => $contribuyente->id, ...$atributos])
        ->autorizado()
        ->create();

    $factura = FacturaData::from($payload);
    $factura->infoTributaria->claveAcceso = ClaveAcceso::fromString((string) $registro->clave_acceso);
    Storage::put($path = "comprobantes/{$registro->clave_acceso}.xml", ConstruirXml::render($factura));
    $registro->update(['xml_path' => $path]);

    return $registro;
}
