<?php

use App\Sri\Contracts\SriGateway;
use App\Sri\Contracts\XmlSigner;
use App\Sri\Data\Factura\FacturaData;
use App\Sri\Enums\Ambiente;
use App\Sri\Exceptions\EmisionFallida;
use App\Sri\Firma\FakeXmlSigner;
use App\Sri\Gateways\FakeSriGateway;
use App\Sri\Pipeline\EmisionEnCurso;
use App\Sri\Pipeline\EmitirComprobante;
use App\Sri\Respuestas\MensajeSri;
use App\Sri\Respuestas\RespuestaAutorizacion;
use App\Sri\Respuestas\RespuestaRecepcion;
use App\Sri\Respuestas\RespuestaValidez;
use App\Sri\ValueObjects\CertificadoFirma;
use App\Sri\ValueObjects\ClaveAcceso;
use App\Sri\ValueObjects\CodigoNumerico;

beforeEach(function () {
    $this->gateway = new FakeSriGateway;
    $this->signer = new FakeXmlSigner;
    $this->app->instance(SriGateway::class, $this->gateway);
    $this->app->instance(XmlSigner::class, $this->signer);
    config()->set('sri.autorizacion.espera_ms', 0);
});

function emision_de_factura(): EmisionEnCurso
{
    return new EmisionEnCurso(
        comprobante: FacturaData::from(payload_factura()),
        certificado: CertificadoFirma::desdeBase64(base64_encode('certificado-dummy'), 'secreto'),
        codigoNumerico: CodigoNumerico::fromString(CODIGO_NUMERICO_PRUEBA), // clave reproducible
    );
}

it('emite una factura de punta a punta encadenando clave, XML, firma, recepción y autorización', function () {
    $emision = app(EmitirComprobante::class)->emitir(emision_de_factura());

    // con el mismo payload y código numérico, la clave y el XML son los que
    // producen el value object y ConstruirXml por separado
    $claveEsperada = (string) clave_acceso_de_prueba('factura');
    $xmlEsperado = xml_de_prueba('factura');

    expect($emision->claveAcceso()->value)->toBe($claveEsperada)
        ->and($emision->xml)->toBe($xmlEsperado)
        ->and($emision->xmlFirmado())->toBe($xmlEsperado.'<!--firma-fake-->')
        // el gateway recibió el XML FIRMADO, no el original
        ->and($this->gateway->xmlRecibido)->toBe($emision->xmlFirmado())
        ->and((string) $this->gateway->claveConsultada)->toBe($claveEsperada)
        ->and($emision->recepcion?->recibida())->toBeTrue()
        ->and($emision->autorizacion?->autorizado())->toBeTrue();
});

it('aborta en recepción cuando el SRI devuelve el comprobante', function () {
    $this->gateway->devolverComprobantes();

    try {
        app(EmitirComprobante::class)->emitir(emision_de_factura());
        $this->fail('Debió lanzar EmisionFallida');
    } catch (EmisionFallida $fallo) {
        expect($fallo->etapa)->toBe('recepcion')
            ->and((string) $fallo->mensajes[0])->toContain('ERROR SECUENCIAL REGISTRADO')
            // nunca llegó a consultar la autorización
            ->and($this->gateway->claveConsultada)->toBeNull();
    }
});

it('consulta la autorización cuando recepción devuelve porque el SRI ya tiene la clave: :dataset', function (string $codigo, string $mensaje) {
    $this->gateway->devolverEnRecepcion($codigo, $mensaje);

    $emision = app(EmitirComprobante::class)->emitir(emision_de_factura());

    // no es un error del comprobante: el desenlace lo da la autorización
    expect($emision->recepcion?->recibida())->toBeFalse()
        ->and((string) $this->gateway->claveConsultada)->toBe($emision->claveAcceso()->value)
        ->and($emision->autorizacion?->autorizado())->toBeTrue();
})->with([
    'clave registrada (43)' => ['43', 'CLAVE ACCESO REGISTRADA'],
    'clave en procesamiento (70)' => ['70', 'CLAVE DE ACCESO EN PROCESAMIENTO'],
]);

it('termina no autorizado si la autorización de la clave ya registrada fue rechazada', function () {
    $this->gateway->devolverEnRecepcion('43', 'CLAVE ACCESO REGISTRADA')->rechazarAutorizacion();

    try {
        app(EmitirComprobante::class)->emitir(emision_de_factura());
        $this->fail('Debió lanzar EmisionFallida');
    } catch (EmisionFallida $fallo) {
        expect($fallo->etapa)->toBe('autorizacion');
    }
});

it('queda pendiente de autorización si el SRI aún procesa la clave', function () {
    $this->app->instance(SriGateway::class, new class implements SriGateway
    {
        public function recibir(string $xmlFirmado, Ambiente $ambiente): RespuestaRecepcion
        {
            return new RespuestaRecepcion('DEVUELTA', [
                new MensajeSri('70', 'CLAVE DE ACCESO EN PROCESAMIENTO', 'ERROR'),
            ]);
        }

        public function autorizar(ClaveAcceso $claveAcceso, Ambiente $ambiente): RespuestaAutorizacion
        {
            return new RespuestaAutorizacion('EN PROCESO');
        }

        public function consultarEstado(ClaveAcceso $claveAcceso, Ambiente $ambiente): RespuestaValidez
        {
            throw new LogicException('La emisión no consulta la validez.');
        }
    });

    try {
        app(EmitirComprobante::class)->emitir(emision_de_factura());
        $this->fail('Debió lanzar EmisionFallida');
    } catch (EmisionFallida $fallo) {
        // queda `recibido` (no `devuelto`): no se reenvía (nota 2, §9.18)
        expect($fallo->etapa)->toBe('autorizacion_pendiente');
    }
});

it('aborta en autorización cuando el SRI rechaza el comprobante', function () {
    $this->gateway->rechazarAutorizacion();

    try {
        app(EmitirComprobante::class)->emitir(emision_de_factura());
        $this->fail('Debió lanzar EmisionFallida');
    } catch (EmisionFallida $fallo) {
        expect($fallo->etapa)->toBe('autorizacion')
            ->and((string) $fallo->mensajes[0])->toContain('CLAVE ACCESO REGISTRADA');
    }
});

it('genera un código numérico aleatorio cuando la emisión no fija uno', function () {
    $emision = new EmisionEnCurso(
        comprobante: FacturaData::from(payload_factura()),
        certificado: CertificadoFirma::desdeBase64(base64_encode('certificado-dummy'), 'secreto'),
    );

    app(EmitirComprobante::class)->emitir($emision);

    // los primeros 39 dígitos (fecha+codDoc+ruc+ambiente+serie+secuencial)
    // son deterministas; el código numérico varía por comprobante
    $claveConCodigoFijo = (string) clave_acceso_de_prueba('factura');

    expect($emision->claveAcceso()->value)
        ->toHaveLength(49)
        ->toStartWith(substr($claveConCodigoFijo, 0, 39));
});
