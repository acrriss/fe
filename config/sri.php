<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web services del SRI (comprobantes electrónicos, esquema offline)
    |--------------------------------------------------------------------------
    */

    'wsdl' => [
        'pruebas' => [
            'recepcion' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline?wsdl',
            'autorizacion' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/AutorizacionComprobantesOffline?wsdl',
            // consulta de validez (§8): estado vigente, anulaciones incluidas
            'consulta' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/ConsultaComprobante?wsdl',
        ],
        'produccion' => [
            'recepcion' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline?wsdl',
            'autorizacion' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/AutorizacionComprobantesOffline?wsdl',
            'consulta' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/ConsultaComprobante?wsdl',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Firmador XAdES-BES (jar heredado, invocado vía java)
    |--------------------------------------------------------------------------
    */

    'firmador' => [
        // 'nativo' (XAdES-BES en PHP puro, default) o 'jar' (firmador Java
        // heredado, fallback de emergencia). El nativo está validado contra
        // el SRI real (AUTORIZADO en ambiente de pruebas, 2026-07-10).
        'driver' => env('SRI_FIRMADOR_DRIVER', 'nativo'),
        'jar' => env('SRI_FIRMADOR_JAR', resource_path('firmador/sri.jar')),
        'java' => env('SRI_JAVA_BIN', 'java'),
        'timeout' => env('SRI_FIRMADOR_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Certificados: binario openssl para el fallback de .p12 legacy
    |--------------------------------------------------------------------------
    */

    'certificados' => [
        'openssl' => env('SRI_OPENSSL_BIN', 'openssl'),
        // vigencia del enlace hospedado de carga de certificado (§11, 7d)
        'enlace_ttl_horas' => env('SRI_CERTIFICADOS_ENLACE_TTL_HORAS', 72),
    ],

    /*
    |--------------------------------------------------------------------------
    | Autorización: reintentos de consulta tras la recepción
    |--------------------------------------------------------------------------
    |
    | El SRI no autoriza instantáneamente; el legado dormía 5 s fijos. Aquí
    | se consulta hasta `intentos` veces esperando `espera_ms` entre cada una.
    |
    */

    'autorizacion' => [
        'intentos' => env('SRI_AUTORIZACION_INTENTOS', 5),
        'espera_ms' => env('SRI_AUTORIZACION_ESPERA_MS', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Anulación: conciliación con la consulta de validez del SRI (§8)
    |--------------------------------------------------------------------------
    |
    | El plazo para anular en línea es el día 7 del mes siguiente a la
    | emisión, corrido al siguiente día hábil (Res. NAC-DGERCGC25-00000014,
    | Art. 3), más 5 días hábiles de aceptación del receptor en retenciones
    | y notas de crédito/débito (Art. 4). Solo se descuentan los fines de
    | semana: el margen absorbe los feriados (nacionales o locales) y el
    | retraso del SRI en reflejar la anulación.
    |
    */

    'anulacion' => [
        'margen_dias_habiles' => env('SRI_ANULACION_MARGEN_DIAS_HABILES', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks: notificaciones firmadas a integradores (§11)
    |--------------------------------------------------------------------------
    */

    'webhooks' => [
        // timeout (s) de cada intento de entrega
        'timeout' => env('SRI_WEBHOOKS_TIMEOUT', 10),
        // días antes del vencimiento del certificado en los que se publica
        // certificado.por_vencer (una vez por umbral, con el comando diario)
        'certificado_umbrales_dias' => [30, 7, 1],
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotencia de emisión (cabecera Idempotency-Key, §11)
    |--------------------------------------------------------------------------
    */

    'idempotencia' => [
        // vida útil de una clave: pasada, se poda y puede reutilizarse
        'ttl_horas' => env('SRI_IDEMPOTENCIA_TTL_HORAS', 24),
        // ventana en la que una petición sin respuesta se considera "en
        // curso" (409); pasada, se asume proceso muerto y se reprocesa
        'en_curso_segundos' => env('SRI_IDEMPOTENCIA_EN_CURSO_SEGUNDOS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Aviso de consumo de la cuota mensual
    |--------------------------------------------------------------------------
    */

    'cuota' => [
        // porcentajes de la cuota del plan en los que se avisa al
        // contribuyente directo (una vez por umbral y por mes)
        'umbrales_aviso' => [80, 100],
    ],

    /*
     * RUC del proveedor del sistema de facturación (Resolución
     * NAC-DGERCGC26-00000027, Art. 5). Se emite como un campoAdicional en
     * cada comprobante. Vacío = no se emite el campo, que es lo correcto
     * para un emisor con sistema propio.
     */
    'ruc_proveedor' => env('SRI_RUC_PROVEEDOR', ''),

];
