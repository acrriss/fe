<?php

use App\Sri\Enums\Ambiente;
use App\Sri\Gateways\SoapSriGateway;

/*
 * El cliente SOAP se construye sin red (WSDL local) y cada llamada tiene
 * timeouts explícitos. Nada de esto habla con los servidores del SRI.
 */

/**
 * Gateway que expone su cliente SOAP para inspeccionarlo.
 */
function gateway_inspeccionable(): SoapSriGateway
{
    return new class extends SoapSriGateway
    {
        public function clienteDe(string $servicio, Ambiente $ambiente): SoapClient
        {
            return $this->cliente($servicio, $ambiente);
        }
    };
}

it('construye el cliente desde el WSDL local, con las operaciones del SRI', function (string $servicio, string $operacion) {
    $cliente = gateway_inspeccionable()->clienteDe($servicio, Ambiente::Pruebas);

    expect(implode(' ', $cliente->__getFunctions()))->toContain("{$operacion}(");
})->with([
    'recepción' => ['recepcion', 'validarComprobante'],
    'autorización' => ['autorizacion', 'autorizacionComprobante'],
    'consulta de validez' => ['consulta', 'consultarEstadoAutorizacionComprobante'],
]);

it('apunta al endpoint del ambiente, no al soap:address del WSDL', function (Ambiente $ambiente, string $host) {
    $cliente = gateway_inspeccionable()->clienteDe('autorizacion', $ambiente);

    // __setLocation devuelve la location vigente
    expect($cliente->__setLocation())->toBe("https://{$host}/comprobantes-electronicos-ws/AutorizacionComprobantesOffline");
})->with([
    'pruebas' => [Ambiente::Pruebas, 'celcer.sri.gob.ec'],
    'producción' => [Ambiente::Produccion, 'cel.sri.gob.ec'],
]);

/**
 * Cliente SOAP que no sale a la red: registra el timeout de respuesta
 * vigente en el momento de la llamada.
 */
class ClienteSoapEspia extends SoapClient
{
    public static ?string $timeoutDuranteLaLlamada = null;

    public function __soapCall(string $name, array $args, ?array $options = null, $inputHeaders = null, &$outputHeaders = null): mixed
    {
        self::$timeoutDuranteLaLlamada = (string) ini_get('default_socket_timeout');

        return new stdClass;
    }
}

it('acota el tiempo de respuesta solo durante la llamada', function (Closure $llamar) {
    config()->set('sri.soap.timeout_respuesta', 7);
    ini_set('default_socket_timeout', '60');

    $gateway = new class extends SoapSriGateway
    {
        protected function cliente(string $servicio, Ambiente $ambiente): SoapClient
        {
            return new ClienteSoapEspia(null, ['location' => 'http://127.0.0.1', 'uri' => 'urn:prueba']);
        }
    };

    ClienteSoapEspia::$timeoutDuranteLaLlamada = null;
    $llamar($gateway);

    expect(ClienteSoapEspia::$timeoutDuranteLaLlamada)->toBe('7')
        ->and(ini_get('default_socket_timeout'))->toBe('60');
})->with([
    'autorización' => fn (SoapSriGateway $gateway) => $gateway->autorizar(clave_acceso_de_prueba('factura'), Ambiente::Pruebas),
    'consulta de validez' => fn (SoapSriGateway $gateway) => $gateway->consultarEstado(clave_acceso_de_prueba('factura'), Ambiente::Pruebas),
]);

it('un endpoint caído falla rápido como error técnico y restaura el timeout', function () {
    config()->set('sri.endpoints.pruebas.recepcion', 'http://127.0.0.1:1/recepcion');
    config()->set('sri.soap.timeout_conexion', 2);
    ini_set('default_socket_timeout', '60');

    $inicio = microtime(true);

    expect(fn () => new SoapSriGateway()->recibir('<factura/>', Ambiente::Pruebas))
        ->toThrow(SoapFault::class);

    expect(microtime(true) - $inicio)->toBeLessThan(5)
        ->and(ini_get('default_socket_timeout'))->toBe('60');
});
