<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web services del SRI (comprobantes electrónicos, esquema offline)
    |--------------------------------------------------------------------------
    */

    // WSDL locales (resources/wsdl): el endpoint ?wsdl del SRI a veces no
    // responde o redirige, y sin WSDL no hay cliente SOAP. Son iguales en
    // ambos ambientes; el host real lo fija `endpoints`.
    'wsdl' => [
        'recepcion' => env('SRI_WSDL_RECEPCION', resource_path('wsdl/RecepcionComprobantesOffline.wsdl')),
        'autorizacion' => env('SRI_WSDL_AUTORIZACION', resource_path('wsdl/AutorizacionComprobantesOffline.wsdl')),
        'consulta' => env('SRI_WSDL_CONSULTA', resource_path('wsdl/ConsultaComprobante.wsdl')),
    ],

    'endpoints' => [
        'pruebas' => [
            'recepcion' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline',
            'autorizacion' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/AutorizacionComprobantesOffline',
            // consulta de validez (§8): estado vigente, anulaciones incluidas
            'consulta' => 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/ConsultaComprobante',
        ],
        'produccion' => [
            'recepcion' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline',
            'autorizacion' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/AutorizacionComprobantesOffline',
            'consulta' => 'https://cel.sri.gob.ec/comprobantes-electronicos-ws/ConsultaComprobante',
        ],
    ],

    // Timeouts (s) de cada llamada SOAP. Sin el de respuesta, PHP espera
    // default_socket_timeout (60 s) por llamada: con el SRI lento, una
    // emisión podía retener un worker varios minutos.
    'soap' => [
        'timeout_conexion' => env('SRI_SOAP_TIMEOUT_CONEXION', 10),
        'timeout_respuesta' => env('SRI_SOAP_TIMEOUT_RESPUESTA', 30),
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

        // Reconsulta de los comprobantes que quedaron RECIBIDOS: el SRI
        // tiene hasta 24 h para resolverlos (§5.12, §7.5). Se consulta en
        // segundo plano con estas esperas (s); la última se repite hasta
        // agotar la ventana.
        'reconsulta' => [
            'esperas' => [30, 60, 120, 300, 600, 1800, 3600],
            'ventana_horas' => env('SRI_RECONSULTA_VENTANA_HORAS', 24),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Colas: cada flujo en la suya, con su propio supervisor de Horizon
    |--------------------------------------------------------------------------
    */

    'colas' => [
        'emision' => 'emision',             // ProcesarComprobanteJob
        'autorizacion' => 'autorizacion',   // ReconsultarAutorizacionJob
        'webhooks' => 'webhooks',           // EnviarWebhookJob
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliación: la BD es la fuente de verdad, la cola solo transporte
    |--------------------------------------------------------------------------
    |
    | comprobantes:reconciliar reencola las emisiones que llevan más de estos
    | minutos sin avanzar (job perdido, worker muerto, Redis reiniciado). El
    | margen evita competir con un job que aún está vivo en la cola.
    |
    */

    'reconciliacion' => [
        'pendientes_tras_minutos' => env('SRI_RECONCILIAR_PENDIENTES_TRAS_MINUTOS', 15),
        'recibidos_tras_minutos' => env('SRI_RECONCILIAR_RECIBIDOS_TRAS_MINUTOS', 15),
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
        // días que se conserva el registro de entregas antes de podarlo
        'retencion_dias' => env('SRI_WEBHOOKS_RETENCION_DIAS', 30),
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
