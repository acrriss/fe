# Plan de modernización — Microservicio de Facturación Electrónica SRI (Ecuador)

> Documento vivo. Consolida el análisis del proyecto legado y la hoja de ruta del
> refactor hacia un microservicio moderno, elegante y mantenible.
>
> **Estado:** fases 0–6 y 7a–7d (capa partner COMPLETA: on-behalf, webhooks,
> idempotencia, onboarding y panel) ✅ · **Actualizado:** 2026-07-13
>
> La numeración salta de §11 a §13: la §12 y las §15–16 se retiraron de este plan
> (2026-11-13) y la numeración se conserva para no romper las referencias.

---

## 1. Visión del producto

Construir un **microservicio de facturación electrónica** que:

- **Sea consumido por terceros** vía API HTTP (factura, nota de crédito, nota de
  débito, comprobante de retención, guía de remisión).
- Ofrezca un **dashboard de autoservicio** donde los usuarios:
  - generen y gestionen sus **tokens de acceso**,
  - consulten su **cuota de consumo**,
  - estén asociados a un **plan** (cada plan define su cuota).
- Encapsule toda la complejidad del SRI: clave de acceso, firma XAdES, ciclo
  recepción → autorización, y generación del RIDE (PDF).

---

## 2. Punto de partida (proyecto legado, hoy en `legacy/`)

| Componente | Estado actual |
|---|---|
| Framework | Laravel 5.8 (EOL) |
| PHP | 7.1.3 (EOL) |
| Firma | `java -jar sri.jar` vía `exec()` (XAdES-BES) |
| Transporte SRI | SOAP (`SoapClient`) — modalidades online y offline |
| RIDE | `wkhtmltopdf` (Snappy) desde plantillas Blade |
| Persistencia | MySQL — solo tablas `users` y `comprobantes` |
| Panel | AdminLTE |

### Problemas heredados que este plan corrige

**Arquitectura / código**
- Toda la lógica vive dentro de `store()` de los controllers (cientos de líneas).
- Acceso posicional ilegible al payload: `$factura[array_keys($factura)[0]][array_keys(...)[1]]['fechaEmision']`.
- Duplicación masiva: `ApiSRI` ≈ `ApiOfflineSRI`; `ApiController` ≈ `ApiOfflineController`.
- Supresión de errores con `@` por todas partes; `sleep()` fijos en vez de reintentos.
- Sin tests reales (solo el scaffolding de Laravel).
- Bugs latentes en `recibirWs` (typos `$comprobantes`/`$comprobante`, `mensajesDB`/`mensajesDb`).

**Seguridad (crítico)**
- Certificados `.p12` privados servidos desde `public/` (`sv.p12`, `p12/active.p12`).
- Path traversal / lectura arbitraria de archivos en las rutas `ride/"{url}"` y `xml/"{url}"`.
- `.env` versionado con `APP_KEY` y `APP_DEBUG=true`.
- Posible inyección de comandos en `exec()` (valores del request sin escapar).
- `verify_peer=false` y validación de entrada inexistente.

**Concurrencia**
- Escribe siempre en archivos fijos globales (`public/p12/active.p12`,
  `public/img/logoride.png`): dos peticiones simultáneas se pisan el certificado.

---

## 3. Decisiones tomadas

| Decisión | Elección | Motivo |
|---|---|---|
| **Estrategia de upgrade** | **Reconstruir** sobre esqueleto Laravel 12 limpio, portando la lógica | El dominio es pequeño y el código legado hay que reescribirlo igual; 6 saltos de versión in-place no compensan |
| **Modelo de API** | **Dual: síncrona + asíncrona** | Síncrona para pruebas/bajo volumen; asíncrona (encolada) para producción, robusta ante el SOAP lento del SRI |
| **Ubicación del legado** | Movido a `legacy/` | Referencia consultable mientras se porta la lógica |

---

## 4. Versiones objetivo y tooling

| Componente | Actual | Destino |
|---|---|---|
| PHP | 7.1.3 | **8.4** |
| Laravel | 5.8 | **12.x** (requiere PHP ≥ 8.2) |
| Tests | PHPUnit 7 (sin uso) | **Pest 3** |
| Análisis estático | — | **Larastan (PHPStan) nivel max** |
| Estilo | StyleCI | **Laravel Pint** |
| Modernización de código | — | **Rector** (portar lógica 7.1 → 8.4) |
| Tokens de API (fase 6) | — | **Laravel Sanctum** |

---

## 5. Arquitectura y patrones

El núcleo del refactor es transformar el payload crudo en un modelo de dominio
tipado y expresar el flujo como un **pipeline de acciones**.

### 5.1 Patrones (de mayor a menor impacto)

1. **DTOs tipados con `spatie/laravel-data`** — pilar. Convierte el JSON en
   objetos (`FacturaData`, `InfoTributariaData`, `DetalleData`, `ImpuestoData`…).
   Elimina el acceso posicional y centraliza validación/casting.
2. **Value Objects + Enums (PHP 8.1+)**
   - Enums: `Ambiente`, `TipoEmision`, `TipoComprobante` (codDoc), `EstadoAutorizacion`.
   - Value Objects: `ClaveAcceso` (49 dígitos + verificador módulo 11), `Ruc`, `Secuencial`.
3. **Action Pattern** — clases invocables de responsabilidad única:
   `GenerarClaveAcceso`, `ConstruirXml`, `FirmarXml`, `EnviarRecepcion`,
   `SolicitarAutorizacion`, `GenerarRide`.
4. **Pipeline Pattern** (`Illuminate\Pipeline\Pipeline`) — el flujo es lineal;
   cada Action es una etapa. **Es el núcleo compartido** entre el endpoint
   síncrono (lo ejecuta inline) y el asíncrono (lo ejecuta desde un Job).
5. **Strategy + Factory** por tipo de comprobante — una interfaz
   `ComprobanteBuilder` con una implementación por documento, resuelta según `codDoc`.
6. **Gateway con interfaz** — `SriGateway` (real `SoapSriGateway` / test
   `FakeSriGateway`) y `XmlSigner` (`JarXmlSigner` / fake). Imprescindible para
   testear sin golpear al SRI.
7. **Jobs / Colas** — `ProcesarComprobanteJob` para la modalidad asíncrona.

### 5.2 Superficie de API (dual)

```
POST /api/v1/comprobantes                 → síncrono   (200 + RIDE)
POST /api/v1/comprobantes?async=1         → asíncrono  (202 + id)
GET  /api/v1/comprobantes/{id}            → estado + resultado (polling)
POST /api/v1/comprobantes/{id}/webhook    → (fase 5) notificación push
```

### 5.3 Estructura de directorios propuesta

```
app/
├── Sri/                          (módulo de dominio)
│   ├── Enums/          Ambiente, TipoEmision, TipoComprobante, EstadoAutorizacion
│   ├── ValueObjects/   ClaveAcceso, Ruc, Secuencial
│   ├── Data/           FacturaData, InfoTributariaData, DetalleData…  (laravel-data)
│   ├── Actions/        GenerarClaveAcceso, ConstruirXml, FirmarXml, EnviarRecepcion…
│   ├── Pipeline/       EmitirComprobantePipeline
│   ├── Contracts/      SriGateway, XmlSigner, RideGenerator
│   ├── Gateways/       SoapSriGateway, FakeSriGateway
│   ├── Documents/      ComprobanteBuilder + FacturaBuilder, NotaCreditoBuilder…
│   └── Exceptions/
├── Models/             Comprobante, User, Plan…
├── Http/Controllers/Api/  EmitirComprobanteController (delgado)
└── Jobs/               ProcesarComprobanteJob
```

---

## 6. Testing como pilar

Refactor guiado por tests, con red de seguridad **antes** de tocar la lógica.

- ~~**Golden master (Fase 0):** capturar, desde los `exampleBody*.json` del legado,
  la **clave de acceso** y el **XML** que el código actual produce, como snapshots
  de referencia.~~ **Retirado el 2026-09-20** (ver registro más abajo): el
  sistema superó al legado y los snapshots pasaron de red de seguridad a
  lastre. Hoy el XML y la clave se prueban por invariantes de la ficha y por
  roundtrip sobre lo que el propio sistema genera; los payloads viven en
  `tests/Payloads.php`.
- **Unit tests:** value objects (el módulo 11 tiene casos borde), enums, DTOs y
  cada Action en aislamiento.
- **Feature tests:** el endpoint completo con `FakeSriGateway` + fake signer.
- **Integración (opcional, tag `@integration`, fuera de CI):** ejecuta `sri.jar`
  real para cubrir la firma.
- **Calidad verificable en CI:** Larastan nivel max + Pint.

---

## 7. Fases de ejecución

| Fase | Contenido | Resultado |
|---|---|---|
| **0. Red de seguridad** ✅ → retirada | Fixtures golden-master (XML + clave de acceso) desde los `exampleBody*.json`; documentar la estructura real de cada tipo | Cumplió su función durante las fases 1-6; retirada el 2026-09-20 (`fixtures/golden/` y `tools/golden/` eliminados) |
| **1. Esqueleto** ✅ | Laravel 12 + PHP 8.4; Pest, Larastan, Pint, Rector; migraciones portadas | Laravel 12.62 en la raíz; `composer quality` en verde |
| **2. Dominio** ✅ | Enums, Value Objects, DTOs con laravel-data | `app/Sri/` — clave golden reproducida desde el DTO |
| **3. Lógica** ✅ | Actions + Pipeline + Gateway/Signer con fakes | Endpoint síncrono funcionando; XML golden byte a byte |
| **4. Endurecimiento** ✅ | Errores de dominio → 422, rate limiting, límites de payload, JSON forzado en API, jar versionado fuera de public | Apto para exponer |
| **5. Microservicio** ✅ | Persistencia con estados, Job cifrado, API síncrona **y** asíncrona, consulta por uuid, RIDE (dompdf), OpenAPI | Consumible por terceros |
| **6a. Multi-tenant + API autenticada** ✅ | Contribuyente/Plan/User, Sanctum, certificado cifrado, cuotas, rate limit por plan | API lista para terceros con tenancy |
| **6b. Dashboard UI** ✅ | Panel Inertia + Vue 3: registro/login, resumen con consumo vs. cuota, comprobantes con descargas, tokens, configuración (certificado/logo) | Autoservicio completo |

---

## 8. Visión de la fase 6 (dashboard, tokens, planes y cuotas)

- **Tokens de acceso:** Laravel Sanctum (tokens personales por usuario/aplicación).
- **Planes:** tabla `plans` (nombre, cuota mensual, límite de tasa); relación
  `users.plan_id`.
- **Cuotas:** contador de consumo por usuario + periodo; se apoya en el rate
  limiting nativo de Laravel para el límite por minuto y en un contador
  persistente para la cuota mensual.
- **Dashboard:** panel para emitir/gestionar tokens, ver consumo vs. cuota e
  historial de comprobantes.

---

## 9. Trabajo futuro (backlog)

- ~~Firmador XAdES-BES nativo en PHP~~ ✅ 2026-07-10: `XadesXmlSigner`
  (firma en ~9 ms, en memoria, sin Java ni clave por argv). Validado de
  punta a punta contra el SRI real (AUTORIZADO en ambiente de pruebas).
  Estrategia: `VerificadorXades` como oráculo (la firma del jar, aceptada
  por el SRI, verifica al 100% con nuestro C14N) + driver conmutable
  `sri.firmador.driver` (default `nativo`, `jar` de fallback). Capa de
  entrada compartida: `app/Sri/Certificados/LectorPkcs12` (validación de
  certificados, fallback `openssl -legacy`, clave vía env nunca argv).
  Limpieza pendiente: eliminar Java/`sri.jar` cuando el nativo acumule
  rodaje en producción.
- ~~Test de integración de la firma con JRE~~ ✅ cubierto por
  `JarXmlSignerTest` (jar real) y `XadesXmlSignerTest`/`VerificadorXadesTest`
  (nativo); ambos se saltan si falta el binario.
- ~~Reintento de comprobantes devueltos reutilizando clave/secuencial (§5.10)~~
  ✅ 2026-07-08: `POST /api/v1/comprobantes/{id}/reintentar` (sync y async);
  reutiliza registro y clave, valida que los componentes de la clave no
  cambien, no consume cuota adicional.
- ~~Código de barras Code 128 en el RIDE (§9.20)~~ ✅ 2026-07-10:
  `GeneradorCodigoBarras` (picqer/php-barcode-generator) como data-uri SVG
  bajo la clave de acceso, en los RIDE de todos los tipos.
- ~~Tipos faltantes: notaDebito, guiaRemision, liquidacionCompra~~ ✅
  2026-07-11: DTOs + `xmlArray` + plantilla RIDE + registro en Form Request
  y parser; `versionEsquema()` por tipo (05/06 en 1.0.0, 03 en 1.1.0).
  **Pendiente**: validarlos contra el SRI real (se construyeron desde la
  ficha, sin prueba de autorización real).

### Backlog abierto

- **Limpieza de Java/`sri.jar`**: retirar `JarXmlSigner`, el jar y su config
  ahora que el nativo es default y está validado (tras algo de rodaje).
- **Validar los 3 tipos nuevos** emitiendo uno de cada uno en el ambiente de
  pruebas del SRI.
- ~~Webhooks de notificación al autorizar (alternativa al polling)~~ ✅
  2026-07-12: fase 7b — ver §11 y su registro.
- ~~Documentación navegable de la API (Scalar en `/docs`)~~ ✅ 2026-07-11:
  Scalar bundled con Vite (`resources/js/docs.js`), público en `/docs`,
  sirve `docs/openapi.yaml` (actualizado con los 6 tipos); enlazado desde
  la página de Tokens del panel.
- **Emisión de prueba desde el panel** (formulario manual de factura).
- **Browser tests de Pest** para el panel (cazan bugs de UI como el
  shadowing de props ya sufrido).
- **Gestión de planes/facturación del servicio** (upgrade/downgrade, pagos).
- **Verificación de propiedad del RUC (anti-suplantación)** — ver §10.
- **Capa de integración partner/plataforma** (POS/ERPs que emiten en nombre
  de sus clientes) — ver §11. Eleva la prioridad de los webhooks (7b) y de
  la idempotencia de emisión (7c).

## 10. Diseño: verificación de propiedad del RUC (anti-suplantación)

Análisis de un hueco de seguridad del registro (2026-07-11). Pendiente de
implementar; se ancla desde el diseño de la tabla `contribuyentes`.

### El problema

Hoy el registro pide un RUC **autodeclarado, sin verificación y con unicidad
global inmediata** (`unique:contribuyentes,ruc`). Dos riesgos, muy distintos:

- **Emisión fraudulenta con firma ajena → en la práctica NO es posible.** La
  ficha (§11, error **39 "Firma electrónica del emisor no es válida"**)
  confirma que el SRI valida la firma contra el emisor: no se obtiene
  `AUTORIZADO` para un RUC que no se controla. Daño bajo.
- **Secuestro del RUC (squatting) → problema real.** Cualquiera reserva un RUC
  ajeno y, por la unicidad dura, el dueño real ya no puede registrarse. Es una
  denegación de registro trivial de ejecutar.

### Principio rector

La propiedad del RUC **no debe nacer del registro autodeclarado**, sino de una
verificación respaldada por el certificado/SRI. El certificado + el SRI son la
única prueba de control: nadie salvo el titular puede cargar un `.p12` que el
SRI vincule al RUC, ni obtener un `AUTORIZADO`.

### Modelo de dos ejes ortogonales

No mezclar propiedad del RUC con estado comercial:

| Eje | Responde | Estados |
|---|---|---|
| **A. Propiedad del RUC** | ¿controla este RUC? | `no_verificado` → `verificado` |
| **B. Estado comercial** | ¿cliente legítimo/activo? | `prueba` · `pagado_activo` · `moroso`… |

Un cliente que paga y aún no emite es `no_verificado` + `pagado_activo`: estado
**válido**, no un limbo. El pago es señal de legitimidad en un eje distinto.

### Mecanismos

1. **Unicidad diferida (defensa primaria del squatting).** El RUC solo se
   vuelve exclusivo cuando el contribuyente está `verificado`. Cuentas no
   verificadas no bloquean el RUC. **Nota MySQL** (no soporta índices únicos
   parciales): guardar `ruc` (no único) + `ruc_verificado` *nullable* con
   índice único, que se rellena solo al verificar (MySQL admite múltiples
   `NULL` en un índice único).
2. **Verificación por el SRI (universal, sin parsing).** El primer `AUTORIZADO`
   marca `verificado_en`. Delega en el SRI la relación cédula↔RUC↔representante
   legal; funciona para **todas** las CAs sin conocerlas.
   - **La verificación es el RESULTADO de emitir, no una puerta previa**: la
     emisión siempre se puede intentar (con certificado válido); el primer
     `AUTORIZADO` verifica. Así no hay círculo vicioso ni bloqueo.
3. **Verificación por identidad del certificado (acelerador incremental).**
   Al cargar el `.p12`, extraer la identificación del *subject* y exigir que
   coincida con el RUC (RUC = cédula+`001`, o RUC embebido). Verifica **sin
   emitir** — resuelve el caso del cliente pagado que aún no emite.
   - **No depende de tener certificados de todas las CAs**: se construye como
     registro extensible `CA → regla`, empezando por Security Data (el único
     que tenemos), con heurística CA-agnóstica como señal provisional y
     recolección de *subjects* (dato público) de uploads reales para sumar
     reglas con datos, no suposiciones. Si no reconocemos la CA, la cuenta se
     verifica igual por la vía del SRI (mecanismo 2).
4. **Expiración de cuentas no verificadas (higiene, NO defensa).** Comando
   programado `contribuyentes:prune-unverified` (patrón `sanctum:prune-expired`).
   - **Triple candado:** `no_verificado` **Y** sin comprobantes **Y** **sin plan
     pagado activo** **Y** más viejo que el TTL (configurable, ~14 días).
   - **Regla de oro:** ⚠️ nunca borrar una cuenta con algún comprobante
     autorizado (retención fiscal legal de 7 años en Ecuador).
   - Aviso previo por correo a mitad del TTL; nunca es castigo.
   - **No sustituye la unicidad diferida**: por sí sola no frena el squatting
     (hay ventana + re-registro keep-alive). Es limpieza sobre esa base.

### Manejo del cliente pagado que aún no emite

- **No se borra** (candado de plan pagado en el pruning).
- **No se bloquea** (la verificación es resultado de emitir, no requisito previo).
- **Puede verificarse ya** subiendo su certificado (mecanismo 3), o al primer
  `AUTORIZADO`. Como mucho, un *nudge* suave; nunca penalización.

### Orden de implementación sugerido

1. `verificado_en` + unicidad diferida + pruning con exclusión de pagados.
2. Verificación por primer `AUTORIZADO` **y** por match de certificado
   (Security Data primero), en paralelo.
3. Comando de expiración de no-verificadas (con el candado de plan pagado).

### Registro de la Fase 6b (2026-07-07)

- **Stack elegido por el usuario: Inertia v3 + Vue 3** (+ Tailwind 4 del
  esqueleto, plugin Vue en Vite). Sin librería de componentes.
- **Auth de panel por sesión**: login (throttle 6/min), registro que crea
  Contribuyente + primer usuario en transacción, logout.
- **Páginas** (`resources/js/Pages/`): `Auth/Login`, `Auth/Registro`,
  `Panel/Inicio` (stat tiles de consumo vs. cuota con medidor accesible,
  totales y últimas emisiones), `Panel/Comprobantes` (paginado + descargas
  RIDE/XML), `Panel/Tokens` (crear/revocar; token visible una sola vez vía
  flash), `Panel/Configuracion` (datos, certificado .p12 por upload, logo).
- `HandleInertiaRequests` comparte `auth.user`, `auth.contribuyente`
  (con flags de certificado/logo) y mensajes flash; aviso persistente si
  falta el certificado. Estados siempre con etiqueta + icono (nunca solo
  color) vía `EstadoBadge`.
- Descargas del panel reutilizan `DescargarRideController` (la comprobación
  de tenancy funciona igual con sesión) + endpoint XML propio.
- Seeder de planes base (gratis/emprendedor/empresa).
- Suite: 120 tests / 384 aserciones (16 nuevas de panel con
  `assertInertia`); PHPStan max limpio; assets compilando en Vite.

### Registro de la Fase 6a (2026-07-07)

- **Modelo multi-tenant** (decisiones del usuario: usuario∈1 contribuyente;
  certificado almacenado): `Contribuyente` (RUC único, razón social, logo,
  **certificado .p12 + clave cifrados** con casts `encrypted`, plan) ·
  `Plan` (cuota mensual, límite/minuto) · `User.contribuyente_id` ·
  `Comprobante.contribuyente_id` (reemplazó a `user_id`).
- **Auth Sanctum**: endpoints de comprobantes bajo `auth:sanctum`;
  `POST /api/v1/tokens` intercambia credenciales por token.
- **Certificado**: `PUT /api/v1/contribuyente/certificado` (cifrado en
  reposo, verificado por test). El payload de emisión ya no transporta
  `info.p12` (se ignora si viene) y **el Job ya no acarrea secretos** —
  resuelto el pendiente de la fase 4.
- **Tenancy estricta**: el RUC del payload debe ser el del contribuyente
  autenticado (422); consultas/RIDE de comprobantes ajenos responden 404.
- **Cuota y rate limit por plan**: 429 al agotar la cuota mensual; el
  limiter `api` usa `plan.limite_por_minuto` por contribuyente.
- **RIDE con logo del contribuyente** (data-uri embebido si existe).
- Suite: 104 tests / 292 aserciones; PHPStan max limpio.

### Registro de la Fase 5b — RIDE (2026-07-07)

- **Motor elegido: dompdf** (`barryvdh/laravel-dompdf`) — puro PHP, sin
  binarios; el usuario lo aprobó frente a Browsershot y wkhtmltopdf.
- **`ComprobanteXmlParser`** (XML → DTO): el RIDE se genera desde el XML
  firmado almacenado (la fuente de verdad legal). Verificado por
  **roundtrip byte a byte** contra los golden (parse → render == original);
  la firma en namespace `ds:` queda naturalmente fuera.
- Plantillas Blade (`resources/views/ride/`): base común + factura, nota de
  crédito y retención, conforme al Anexo 2 (código de barras opcional:
  omitido por ahora; logo del emisor llegará con la fase 6).
- `GET /api/v1/comprobantes/{uuid}/ride` → PDF; 409 si no autorizado, 404
  sin XML; se cachea en `rides/` tras la primera generación.
- Suite: 97 tests / 283 aserciones; PHPStan max limpio.

### Registro de la Fase 5 (2026-07-06)

- **Fuente de verdad**: se incorporó `ficha-tecnica.pdf` (v2.2x, 143 pp.) al
  repo. Validó lo implementado (tablas 1-6, WSDLs, módulo 11, estados
  PPR/AUT/NAT) y aportó estas reglas de diseño:
  - §5.10: tras un rechazo se debe reutilizar **la misma clave de acceso y
    secuencial** → la clave se persiste también en emisiones fallidas.
  - §5.9 / Anexo 2: la clave de acceso ES el número de autorización.
  - Anexo 2: código de barras opcional en el RIDE; fecha de autorización no
    obligatoria en el RIDE del emisor.
- **Persistencia**: modelo `Comprobante` (uuid público, estados via
  `EstadoComprobante` +caso `Fallido`, mensajes json, XML firmado en
  storage privado) + factory con estado `autorizado()`. `user_id` nullable
  hasta la fase 6.
- **`RegistroDeEmision`**: servicio compartido crear/completar/fallar; mapea
  etapa del fallo → estado (recepción→devuelto, autorización→no_autorizado,
  autorización pendiente→recibido, firma→fallido).
- **Async**: `ProcesarComprobanteJob` (**ShouldBeEncrypted**: transporta el
  certificado; tries=3 con backoff, failed() → fallido) ejecuta el mismo
  pipeline. `POST /api/v1/comprobantes?async=1` → 202 + uuid;
  `GET /api/v1/comprobantes/{uuid}` para polling (`ComprobanteResource`,
  XML solo cuando autorizado).
- **OpenAPI**: `docs/openapi.yaml` (3.1) con ambas modalidades.
- Suite: 86 tests / 262 aserciones; PHPStan max limpio.
- **RIDE diferido a 5b**: decisión de motor PDF pendiente (dompdf
  recomendado: puro PHP, sin binarios; el wkhtmltopdf del legado está
  abandonado upstream). Portar plantillas de los 5 tipos.

### Registro de la Fase 4 (2026-07-06)

- **Errores de dominio → 422**: la construcción del DTO en el Form Request
  captura `DatoInvalido` y las excepciones de laravel-data/Carbon (campo
  faltante, enum desconocido, fecha malformada, RUC inválido…) y las
  convierte en errores de validación con mensaje útil; render global de
  `DatoInvalido` en `bootstrap/app.php` como red de seguridad.
- **API siempre JSON** (`shouldRenderJsonWhen` para `api/*`).
- **Rate limiting**: `throttleApi()` + limiter `api` explícito (60/min por
  usuario o IP); en la fase 6 el límite dependerá del plan.
- **Límites de payload**: `info.p12` ≤ 120 000 chars base64, clave ≤ 255.
- **`sri.jar` versionado** en `resources/firmador/` (estaba en
  `storage/app/`, que está git-ignored — no habría llegado a producción).
- 9 tests nuevos de payloads hostiles. Suite: 76 tests / 222 aserciones;
  PHPStan max limpio.
- **Pendiente señalado**: los certificados reales del legado siguen en disco
  (`legacy/public/sv.p12`, `legacy/public/p12/active.p12`, git-ignored);
  conviene borrarlos o moverlos fuera del repo. La clave del certificado
  viaja como argv al jar (visible en `ps` local): mitigable a futuro con un
  firmador XAdES nativo en PHP.

### Registro de la Fase 3 (2026-07-04)

- **Actions** (`app/Sri/Actions/`): `GenerarClaveAcceso` (código numérico
  aleatorio por defecto), `ConstruirXml`, `FirmarXml`, `EnviarRecepcion`,
  `SolicitarAutorizacion` (reintentos configurables vs. el sleep fijo del
  legado). `GenerarRide` quedó **diferido**: exige decidir wkhtmltopdf vs.
  dompdf y portar las plantillas Blade del legado.
- **Pipeline** `EmitirComprobante` (Illuminate\Pipeline): núcleo compartido
  que el endpoint síncrono ejecuta inline y el Job asíncrono reutilizará.
- **Contracts + dobles**: `SriGateway` (SOAP real con parseo tolerante a
  objeto-vs-lista + `FakeSriGateway`), `XmlSigner` (`JarXmlSigner` con
  Process/timeout/temporales aislados por emisión + `FakeXmlSigner`).
- **Seguridad ya corregida respecto al legado**: certificado por emisión en
  memoria (`CertificadoFirma`), jar fuera de `public/` (storage), argumentos
  de proceso escapados, sin archivos globales compartidos entre peticiones.
- **HTTP**: `POST /api/v1/comprobantes` (síncrono), Form Request que
  normaliza el contrato legado `{factura: …, info: …}`, controller delgado
  (~40 líneas vs. ~150 del legado), errores 422 con etapa y mensajes del SRI.
- **Java no está instalado en la máquina de desarrollo**: la firma real
  queda cubierta por el contract + fake; añadir un test de integración
  cuando haya JRE (pendiente).
- Suite: 67 tests + 1 todo / 195 aserciones; PHPStan max sin errores.
- Dependencias añadidas: `spatie/array-to-xml` ^3.4 (la misma lib del
  legado) y `laravel/sanctum` (vía `install:api`, para los tokens de la fase 6).

### Registro de la Fase 2 (2026-07-04)

- Módulo `app/Sri/` creado: 5 enums (`Ambiente`, `TipoEmision`,
  `TipoComprobante` con codDoc/rootElement/versionEsquema,
  `TipoIdentificacion`, `EstadoComprobante`), 4 value objects (`ClaveAcceso`,
  `Ruc`, `Secuencial`, `CodigoNumerico`), excepción de dominio `DatoInvalido`.
- `ClaveAcceso::generar()` **reproduce la clave golden del legado** y todos los
  vectores del módulo 11; `fromString()` valida el dígito verificador.
- DTOs con laravel-data para factura, nota de crédito y retención:
  normalización 1-vs-N (`Payload::lista`), fechas `dd/mm/aaaa` → CarbonImmutable,
  cast genérico `ValueObjectCast`, importes como string (pass-through al XML).
- Decisiones aplicadas: el `codDoc` del payload se ignora (lo define la clase
  del comprobante); `CodigoNumerico::aleatorio()` disponible para reemplazar el
  hardcodeado del legado; la nota de crédito golden tiene 2 detalles con
  impuesto-objeto (normalización 1-vs-N cubierta por tests).
- Suite: 43 tests / 128 aserciones; PHPStan nivel max sin errores.

### Registro de la Fase 1 (2026-07-03)

- Laravel **12.62** / PHP **8.4.22** instalado en la raíz (el legado sigue
  intacto en `legacy/`); Herd vuelve a servir `https://fe.test` (200).
- Tooling: Pest 4.7 (+plugin Laravel), Larastan 3.10 (nivel max, 0 errores),
  Pint (preset laravel, excluye `legacy/` y `tools/`), Rector 2.5 (sets PHP 8.4),
  spatie/laravel-data 4.23.
- Scripts: `composer lint` · `composer analyse` · `composer quality`
  (pint + phpstan + tests).
- Migración `comprobantes` portada y modernizada (PK `id`, snake_case,
  `importe_total` decimal, columnas nuevas `clave_acceso` única y `estado`
  para el flujo asíncrono). SQLite para dev/tests.
- Suite inicial: 11 tests / 53 aserciones en verde — incluye la suite de
  regresión sobre `fixtures/golden/` (integridad, módulo 11 re-verificado,
  XML bien formado).
- Repo git inicializado (`main`); `.gitignore` protege los secretos del
  legado (`legacy/.env`, certificados `.p12`). **Primer commit pendiente.**

### Registro de la Fase 0 (2026-07-03)

- Fixtures generados para `factura`, `notaCredito` y `comprobanteRetencion`
  (input sanitizado, clave de acceso, XML pre-firma, meta de trazabilidad).
- El algoritmo módulo 11 del legado **coincide con la ficha técnica del SRI**,
  casos borde incluidos (verificación cruzada + `claveAcceso-vectors.json`).
- Contrato del payload documentado en `fixtures/golden/README.md`, con
  hallazgos clave: código numérico `22568496` hardcodeado, `codDoc` erróneo en
  los ejemplos (el nuevo dominio debe derivarlo del tipo), importes como string
  y fechas `dd/mm/aaaa`, y la clave `#omit-xml-declaration` que el legado ignora.

### Registro del retiro de los golden (2026-09-20)

Decisión: dejar de usar el legado como oráculo. Los fixtures ataban el
sistema a un payload de 2022 (IVA 12 %, `codDoc` erróneo en NC/retención,
bloque `info` con el .p12) y a la serialización exacta de `ArrayToXml`, y
ya habían forzado parches: `phpunit.xml` vaciaba `SRI_RUC_PROVEEDOR` para
no romper el byte a byte, `ConstruirXmlTest` corregía el golden con
`str_replace`, y `comprobante_autorizado_con_xml()` tenía un caso especial
porque las tres claves golden eran idénticas.

Qué los reemplaza (cuatro commits, suite en verde en cada uno):

- **`tests/Payloads.php`**: un builder por tipo (los seis) con datos
  vigentes; `payload_emision()`, `payload_comprobante()`,
  `comprobante_de_prueba()`, `xml_de_prueba()`, `clave_acceso_de_prueba()`.
  Los 14 tests que usaban el golden solo como dato de muestra migraron
  mecánicamente.
- **Clave de acceso**: composición campo a campo según la Tabla 1 de la
  ficha y el ejemplo oficial de módulo 11 (§5.2: `41261533` → 6), más los
  casos borde 11 → 0 y 10 → 1 contrastados con una implementación
  independiente en el test.
- **XML**: invariantes estructurales sobre los seis tipos (raíz, `id`,
  `version`, orden `infoTributaria → info<Tipo> → cuerpo`, `codDoc`
  derivado y coherente con la clave, importes literales, wrappers con 1 y N
  elementos). El SRI valida contra .xsd (§5.1), no bytes.
- **Parser y pipeline**: roundtrip `render(parse(render(dto))) ===
  render(dto)` para los seis tipos; el pipeline se contrasta con lo que el
  VO y `ConstruirXml` producen por separado.
- `GoldenFixturesTest` eliminado; `fixtures/golden/` y `tools/golden/`
  borrados del árbol (quedan en el historial).

Lo que se pierde, asumido: la evidencia byte a byte contra lo que el SRI
autorizó al legado. Ya hay comprobantes reales autorizados por el sistema
nuevo. Si algún día hace falta un oráculo externo, el correcto
son los .xsd de la ficha validando el XML generado, no un snapshot.

`legacy/` (212 archivos, 16 MB) salió del árbol en el commit siguiente, sin
tag: el último commit que lo contiene es `b99aff6` (`git log -- legacy/`
lo localiza). La carpeta puede seguir en disco porque guarda certificados y
credenciales reales no versionados; `.gitignore` la ignora entera.

---

## 11. Diseño: capa de integración partner/plataforma

Análisis (2026-07-11) para integrar el servicio con sistemas terceros que
emiten en nombre de **muchos** clientes finales (el caso concreto: un sistema
de inventario/POS propio cuyas facturas internas no tienen validez tributaria
hasta pasar por este servicio). Objetivo declarado: **mínima fricción** para
el cliente final que activa facturación electrónica.

### El problema

El onboarding actual asume autoservicio por contribuyente: registro en el
panel, carga del certificado, creación de token. Para una plataforma que
gestiona N clientes eso no funciona:

- **Fricción**: cada cliente final tendría que registrarse en *nuestro* panel,
  un producto que él no eligió (él compró el POS).
- **Credenciales compartidas**: `POST /v1/tokens` exige email/password de un
  User; la plataforma tendría que conocer o inventar credenciales de sus
  clientes. Inaceptable.
- **Sin aprovisionamiento programático**: no hay forma de crear un
  `Contribuyente` por API.
- **Sin webhooks**: el POS necesita enterarse del resultado (autorizado/
  devuelto) sin polling; ya estaba en el backlog, aquí se vuelve prerequisito.
- **Sin idempotencia**: los reintentos automáticos de un POS ante timeouts
  pueden duplicar emisiones.
- **Facturación**: el cliente de pago es la plataforma (revende o incluye el
  servicio), no el contribuyente final.

### Decisión central: modelo de confianza

| Opción | Cómo | Trade-off |
|---|---|---|
| A. Token por contribuyente entregado al partner | Al aprovisionar, se emite un token scoped al contribuyente; el partner guarda N tokens | Menor radio de daño por token, pero el partner gestiona N secretos y exige usuarios-máquina artificiales |
| **B. Credencial de partner + on-behalf-of (elegida)** | Una credencial de partner; cada request lleva `X-Contribuyente: {uuid}`; middleware resuelve la tenancy | Un solo secreto que rotar, cero fricción por cliente (patrón Stripe Connect). Radio de daño mayor → mitigar con abilities, rate limit por partner y auditoría |

La opción B sirve directamente al objetivo (fricción mínima) y es el patrón
estándar de plataformas. Implementación: modelo `Partner` con `HasApiTokens`
— **Sanctum ya soporta cualquier tokenable**, reutilizamos hashing,
abilities y `last_used_at` sin guard custom. Un middleware
`ResolverContribuyenteDelPartner` valida que el uuid del header pertenezca al
partner (404 si no) y lo expone donde hoy los endpoints leen
`$request->contribuyente()`, de modo que **la API v1 de emisión no cambia de
contrato**: mismo pipeline, misma tenancy estricta, mismos endpoints.

### Dos planos

```
Plano de gestión   /api/partner/v1/…     credencial de partner (sola)
  POST   contribuyentes                  aprovisionar cliente final
  GET    contribuyentes                  listar gestionados + consumo
  PUT    contribuyentes/{uuid}/certificado
  POST   webhooks / GET webhooks/{id}/entregas

Plano de emisión   /api/v1/…  (existente, sin cambios de contrato)
  credencial de partner + X-Contribuyente: {uuid}
  (los tokens de usuario directos siguen funcionando igual)
```

### Requerimientos

**Funcionales**

1. **Entidad Partner** con credenciales API (hasheadas, rotables, revocables)
   y rate limit propio.
2. **Aprovisionamiento**: `POST /partner/v1/contribuyentes` (RUC, razón
   social, dirección…) crea el Contribuyente con `partner_id`, **sin User**.
   Idempotente por `(partner, ruc)`: repetir la llamada devuelve el existente.
3. **On-behalf-of** sobre la API v1 completa (emitir, consultar, reintentar,
   RIDE, certificado) vía `X-Contribuyente`.
4. **Webhooks firmados** (HMAC por endpoint, reintentos con backoff vía queue,
   registro de entregas consultable): `comprobante.autorizado`,
   `comprobante.devuelto`, `comprobante.fallido`, `certificado.por_vencer`.
   Se construyen genéricos: también sirven a cuentas directas.
5. **Idempotencia de emisión**: header `Idempotency-Key`; se persiste clave +
   huella del payload + respuesta; un reintento devuelve la respuesta
   original (o 409 si la huella difiere).
6. **Trazabilidad del partner**: `external_id` (+ `metadata` json) del sistema
   origen en el comprobante, consultable y devuelto en webhooks — el POS
   reconcilia contra sus propios ids.
7. **Certificado con dos vías**: (a) el partner lo sube por API on-behalf;
   (b) *fase posterior*: **enlace de onboarding hospedado** — URL firmada y
   temporal donde el cliente final sube su .p12 directamente con nosotros,
   sin que la clave privada pase por el partner (menos responsabilidad para
   la plataforma, argumento de venta).
8. **Conflicto de RUC**: si el RUC ya está **verificado** en otra cuenta
   (directa o de otro partner) → 409; la unicidad diferida del §10 hace que
   cuentas no verificadas no bloqueen. Flujo de vinculación con
   consentimiento del dueño: fase posterior.
9. **Facturación a nivel partner**: el partner es el cliente de pago; cuota
   mensual agrupada (pool) en su plan, con límite opcional por contribuyente
   gestionado. Los contribuyentes gestionados no requieren `plan_id` propio.
10. **Panel de partner** (fase posterior): contribuyentes gestionados,
    consumo, estado de certificados y de entregas de webhooks.

**No funcionales**: tenancy estricta partner↔contribuyente (404 ante uuid
ajeno, como hoy); auditoría de acciones del partner; el ambiente
(pruebas/producción) sigue viniendo en el payload — un partner puede probar
extremo a extremo contra el ambiente de pruebas del SRI sin infraestructura
extra; superficie partner documentada en el OpenAPI/Scalar.

### Interacción con §10 (verificación de RUC)

Sin cambios de fondo: un contribuyente aprovisionado nace `no_verificado`,
se verifica por certificado (mecanismo 3) o por primer `AUTORIZADO`
(mecanismo 2). El candado del pruning por "plan pagado" se extiende a
"gestionado por partner activo". La unicidad diferida es justamente lo que
permite aprovisionar sin fricción sin abrir la puerta al squatting.

### Fases propuestas

| Fase | Contenido | Resultado |
|---|---|---|
| **7a. Núcleo partner** ✅ | Modelo `Partner` (tokenable Sanctum), plano de gestión (aprovisionar/listar contribuyentes, certificado on-behalf), middleware on-behalf sobre API v1, `external_id`, rate limit por partner | El POS aprovisiona un cliente y emite en su nombre con una sola credencial |
| **7b. Webhooks** ✅ | Endpoints por partner y por contribuyente, firma HMAC, reintentos, registro de entregas | Fin del polling; sirve también a cuentas directas |
| **7c. Idempotencia** ✅ | `Idempotency-Key` en emisión (partner y directos) | Reintentos de POS seguros |
| **7d. Onboarding fino** ✅ | Enlace hospedado de certificado, vinculación de RUC existente con consentimiento, panel de partner, cuotas pool con sublímites | Fricción y responsabilidad mínimas para el partner |

7a es autosuficiente para la primera integración real (un POS puede hacer
polling); 7b/7c la vuelven robusta en producción; 7d es pulido
comercial.

### Registro de la Fase 7a (2026-07-12)

- **Modelo de confianza**: `Partner` tokenable de Sanctum (extiende
  `Authenticatable`, como User); alta por CLI (`partner:crear`, imprime el
  token inicial) y rotación (`partner:token --revocar`). Guard `partner`
  (driver sanctum) + provider `partners` en `config/auth.php`: habilita
  `auth:partner` a futuro y le da a Larastan el tipo `User|Partner` en
  `$request->user()`.
- **Tenancy on-behalf**: middleware `ResolverContribuyente` como única
  fuente de verdad del "contribuyente actual" (User → el suyo; Partner →
  cabecera `X-Contribuyente`, 400 si falta, 404 si el uuid no es de un
  gestionado suyo). Lo usan la API v1 (middleware en el grupo) **y** el
  panel (fallback por sesión). La API v1 no cambió de contrato: los
  tokens de usuario directo funcionan igual.
- **Plano de gestión** `/api/partner/v1` (middleware `SoloPartners`, 403
  para tokens de usuario): `POST /contribuyentes` (idempotente por RUC
  dentro del partner: 200 con el existente; 409 si el RUC es de otra
  cuenta — la vinculación queda para 7d) y `GET /contribuyentes` (consumo
  del mes, estado del certificado, filtro por RUC).
- **Cuota pool**: `Contribuyente::agotoCuotaMensual()` delega en el
  partner cuando `partner_id` no es null (`partners.cuota_mensual`
  nullable = ilimitada); rate limit del limiter `api` por partner
  (`partners.limite_por_minuto`). Los gestionados no llevan plan propio.
- **Trazabilidad**: `external_id` + `metadata` (json) opcionales en la
  emisión, persistidos en el registro y expuestos en `ComprobanteResource`;
  nuevo `GET /api/v1/comprobantes` con filtros `external_id`/`estado`
  (recupera emisiones cuando el integrador perdió la respuesta).
- **Certificado on-behalf**: el `PUT /api/v1/contribuyente/certificado`
  existente funciona con partner + cabecera (verificado por test).
- OpenAPI/Scalar actualizado (sección de partners, cabecera, external_id,
  listados). Suite: 200 tests / 642 aserciones (29 nuevas de 7a);
  PHPStan max limpio.
- **Pendiente (fases siguientes)**: webhooks (7b), `Idempotency-Key` (7c),
  enlace de onboarding hospedado del certificado + vinculación de RUC +
  panel de partner (7d).

### Registro de la Fase 7b (2026-07-12)

- **Modelo**: `WebhookEndpoint` (suscriptor **polimórfico**: un Partner
  recibe los eventos de todos sus gestionados; un Contribuyente, solo los
  suyos; secreto `whsec_…` cifrado en reposo, eventos suscritos en json,
  flag activo) + `WebhookEntrega` (registro consultable por intento:
  estado pendiente/entregada/fallida, código HTTP, error, payload).
- **Eventos** (`EventoWebhook`): `comprobante.autorizado` / `.devuelto` /
  `.no_autorizado` / `.fallido` (mapeados desde el estado final en
  `RegistroDeEmision::completar/fallar/fallarPorErrorTecnico` — este
  último centraliza el `failed()` del job asíncrono, antes inline) y
  `certificado.por_vencer` (comando diario
  `webhooks:certificados-por-vencer`, umbrales 30/7/1 días configurables
  en `sri.webhooks`, programado 08:00).
- **Entrega** (`EnviarWebhookJob`): POST JSON con `X-Evento`, `X-Entrega`
  y firma `X-Firma: v1=HMAC_SHA256(secreto, "{timestamp}.{cuerpo}")` +
  `X-Firma-Timestamp` (verificable y anti-replay). 5 intentos con backoff
  1 m/5 m/30 m/2 h; cada intento actualiza la entrega. El XML firmado no
  viaja: el integrador lo descarga por la API.
- **Gestión** (trait `GestionaWebhooks` compartido): CRUD + entregas en
  `/api/v1/webhooks` (suscriptor = contribuyente actual, funciona
  on-behalf con `X-Contribuyente`) y `/api/partner/v1/webhooks`
  (suscriptor = partner). El secreto solo viaja en la respuesta de
  creación; un endpoint ajeno responde 404.
- OpenAPI/Scalar: sección de webhooks con guía de verificación de firma,
  4 rutas nuevas + espejo partner, schemas de endpoint/entrega/payload.
- Suite: 224 tests / 727 aserciones (24 nuevas de 7b); PHPStan max limpio.
- **Pendiente (fases siguientes)**: `Idempotency-Key` (7c), onboarding
  hospedado del certificado + vinculación de RUC + panel de partner (7d).

### Registro de la Fase 7c (2026-07-13)

- **Middleware `ManejarIdempotencia`** en `POST /comprobantes` y
  `POST /comprobantes/{id}/reintentar` (opt-in por cabecera
  `Idempotency-Key`, sin cabecera no interviene). Modelo
  `ClaveIdempotencia` (`claves_idempotencia`): clave única por
  contribuyente + huella sha256 de `método|URI|cuerpo` (la URI ata
  `?async=1`) + respuesta y código HTTP guardados.
- **Semántica**: misma clave+huella → respuesta original byte a byte con
  `Idempotency-Replayed: true` (también los 422 de negocio: un devuelto
  reintentado no crea otro registro); misma clave+otra huella → 409;
  original en curso (respuesta null, ventana 90 s) → 409; en-curso
  huérfana pasada la ventana → se libera y reprocesa; solo se guardan
  desenlaces deterministas (ante 5xx/401/403/429 la clave queda libre).
  Carrera cubierta por el constraint único (create atómico → 409).
- **Expiración**: TTL 24 h (`sri.idempotencia`, configurable) vía
  `MassPrunable` + `model:prune` diario programado.
- OpenAPI: parámetro `Idempotency-Key` en emisión/reintento + sección de
  uso. Suite: 238 tests / 773 aserciones (14 nuevas); PHPStan max limpio.
- **Pendiente (7d)**: onboarding hospedado del certificado, vinculación
  de RUC verificado, panel de partner, cuotas pool con sublímites.

### Registro de la Fase 7d (2026-07-13)

- **Enlace hospedado de certificado**: `POST /partner/v1/contribuyentes/
  {uuid}/enlace-certificado` (y botón en el panel de partner) genera una
  URL firmada temporal (`sri.certificados.enlace_ttl_horas`, 72 h). La
  página pública (`Certificado/Subir`, middleware `signed` — la firma
  cubre GET y POST) permite al cliente final subir su .p12 + clave
  directamente al servicio: la clave privada nunca pasa por el partner.
- **Sublímites pool**: `contribuyentes.limite_mensual` (nullable) acota a
  un gestionado dentro de la cuota pool; se acepta en el aprovisionamiento
  y en el nuevo `PATCH /partner/v1/contribuyentes/{uuid}` (null lo quita).
- **Vinculación de RUC existente**: modelo `Vinculacion` (pendiente/
  aprobada/rechazada). El partner solicita por API (`POST/GET
  /partner/v1/vinculaciones`, idempotente en pendiente; 404 RUC no
  registrado, 409 ya gestionado) o desde su panel; el dueño la resuelve
  en Configuración (aprobar asigna `partner_id` → on-behalf + cuota pool;
  el panel del dueño muestra aviso de cuenta gestionada). Sin emails en
  esta versión.
- **Panel de partner**: credenciales opcionales en `partners`
  (email/password nullable, comando `partner:credenciales`), guard de
  sesión `partner-web` + `redirectGuestsTo` por rutas (los dos paneles no
  se cruzan: verificado por tests en ambos sentidos). Páginas Inertia
  (`PartnerPanel/`, layout esmeralda): Login, Inicio (consumo pool),
  Contribuyentes (+ enlace de certificado), Webhooks (endpoints +
  registro de entregas), Vinculaciones (solicitar/estado), Tokens
  (rotación, visible una vez).
- OpenAPI: PATCH contribuyentes, enlace-certificado, vinculaciones,
  `limite_mensual`/`limiteMensual` y schema Vinculacion.
- Suite: 272 tests / 922 aserciones (34 nuevas); PHPStan max limpio;
  assets compilados (npm run build).
- **La fase 7 (capa partner/plataforma, §11) queda completa.** Backlog
  nuevo sugerido: evento de webhook `vinculacion.resuelta` (hoy el
  partner consulta por GET), y aviso por correo al dueño cuando llega
  una solicitud de vinculación.

---

## 13. RUC del proveedor en los comprobantes (Resolución NAC-DGERCGC26-00000027)

El SRI creó el registro de proveedores de sistemas de facturación electrónica
(R.O. 335-5S, 28-jul-2026). Su **Art. 5** obliga al emisor a incluir el RUC de
su proveedor en la información adicional del comprobante; la Transitoria
Tercera da 60 días calendario (26-sep-2026).

### Decisiones tomadas (2026-09-17)

- **Lo inyecta `fe`, no el POS ni el partner.** `fe` construye y firma: si el
  campo lo pone el servicio, todos sus integradores cumplen sin hacer nada, y
  un cliente con POS casero no tiene que enterarse de la resolución.
- **Formato confirmado** contra ejemplo del SRI:
  `<campoAdicional nombre="RUC Proveedor">…</campoAdicional>`, con esa
  capitalización exacta. **También debe salir en el RIDE**, como fila del
  bloque de información adicional (junto a Teléfono/Email).
- **Opcional por configuración**: sin `ruc_proveedor` resuelto no se emite el
  nodo. Mantiene los golden byte a byte, respeta al emisor con sistema propio
  (que no tiene proveedor que declarar) y permite desplegar antes de activar.
- **Quién consta**: el criterio es *quién tiene el contrato de facturación
  electrónica con el emisor*. Partner que revende bajo su marca → el del
  partner; contribuyente directo o cliente del POS → el de `fe`
  (0993205451001). Por eso `ruc_proveedor` es por partner, **sin valor por
  defecto silencioso**: se decide en el alta.
- **Dos columnas distintas en `partners`**: `ruc` (quién es el partner
  legalmente, nullable — un partner extranjero no tiene) y `ruc_proveedor`
  (lo que va en cada factura). Solo coinciden cuando el partner declara el
  suyo.
- **Validar con `Ruc::fromString()`, no con regex.** `infoAdicional` es texto
  libre para el SRI: nadie valida ese RUC en recepción, así que un dígito mal
  tecleado se autoriza en silencio en cada factura durante meses. El dígito
  verificador en el alta es la única defensa.
- **Sin autoservicio de partners.** Se mantiene la decisión de §11: un partner
  es una relación comercial que se abre a mano (`partner:crear`, ahora
  interactivo). La cláusula la acepta el partner desde el panel o la API;
  aceptarla el operador por CLI no prueba nada.
- **La puerta va en la emisión, no en el panel**: un partner puede emitir sin
  entrar nunca a la UI.

### ✅ Fase 1 — en producción (2026-09-18)

`infoAdicional` completo: `CampoAdicionalData` + soporte en la base
`ComprobanteData` (los seis tipos lo heredan), etapa `AgregarRucProveedor`
en el pipeline, extracción en `ComprobanteXmlParser` y bloque nuevo en
`ride/base.blade.php`. Activado con `SRI_RUC_PROVEEDOR=0993205451001`.

Verificado de punta a punta contra el ambiente de pruebas del SRI: factura
emitida y autorizada con el campo, visible en el RIDE y en el XML
autorizado que se entrega al comprador.

- **Respuesta a la pregunta que quedaba abierta**: se emitió una segunda
  factura con `SRI_RUC_PROVEEDOR` vacío y **el SRI la autorizó igual**. El
  campo NO se valida en recepción; es un requisito formal que se audita
  después. El 26-sep no era un acantilado, y el interruptor de
  configuración es una válvula de seguridad real.
- **Trampa encontrada**: `json_encode()` sobre SimpleXML descarta los
  atributos de un elemento que además tiene texto, así que
  `<campoAdicional nombre="X">v</campoAdicional>` llegaba al parser como
  `"v"` y el nombre se perdía. Como el RIDE se genera parseando el XML
  almacenado, habría salido con filas sin etiqueta. Se extrae a mano.
- `phpunit.xml` fija `SRI_RUC_PROVEEDOR` vacío: el test que reproduce el
  golden byte a byte leía la variable del entorno del desarrollador y
  pasaba solo mientras estuviera sin definir.
- De paso, al medir el peso de los adjuntos: `barryvdh/laravel-dompdf`
  apaga el subsetting de fuentes que dompdf trae activado, y cada RIDE
  incrustaba DejaVu Sans entera (863 KB → 29 KB al activarlo).

### ⏳ Fases 2-5 — pendientes (≈4 días)

**No las dispara una fecha, las dispara un cliente**: hoy, con el RUC
global, todos los comprobantes cumplen. Solo hacen falta cuando entre un
partner que declare **su propio** RUC en vez del nuestro.

- **Fase 2 · Datos del partner y puerta** (1,5 d) — columnas `ruc` y
  `ruc_proveedor` en `partners`; `partner:crear` interactivo que pregunta
  el RUC propio antes para que la elección del declarado sea una selección
  entre dos valores reales; validación con `Ruc::fromString()`; puerta en
  la emisión (409 sin RUC o sin cláusula aceptada).
- **Fase 3 · Declaración y cláusula** (1-1,5 d) — tabla
  `partner_declaraciones` append-only con el RUC declarado, versión y hash
  del texto aceptado, quién/IP/user-agent y `origen` (panel·api·cli);
  cláusula versionada en el repo obligando al partner a registrarse ante
  el SRI con su CIIU.
- **Fase 4 · Panel del partner** (1 d) — declarar, leer y aceptar; aviso
  persistente mientras esté pendiente; cambiar el RUC exige volver a
  aceptar y abre fila nueva.
- **Fase 5 · API** (0,5 d) — `GET`/`PUT /partner/v1/declaracion` con
  `acepta: true` obligatorio, para el partner que no quiere tocar la UI.

### ⏳ Pendiente: `partner:rectificar-declaracion`

Comando para corregir el `ruc_proveedor` de un partner que no responde o no
tiene acceso al panel. **No se implementa aún**: hoy hay un solo partner y es
propio, y el backfill se hace mejor desde el panel (queda con `origen: panel`,
que es el registro bueno).

Se retoma en cuanto aparezca el primer caso real. Su razón de ser NO es el
backfill —eso lo cubren el panel (§4) y la API (§5)— sino ser **el único
camino fuera de la UI que sigue escribiendo la fila de declaración**: sin él,
alguien corregirá el RUC con `tinker` escribiendo directo en la columna y
romperá el rastro de la tabla cuya única razón de existir es el rastro.

Debe registrar `origen: cli` y un `--motivo`, y avisar en pantalla de que una
rectificación por CLI no sustituye la aceptación del partner.

## 14. Anexos 21–26 de la ficha técnica 2.34 (leyendas y campos obligatorios)

La ficha 2.34 (jul-2026) trae dos anexos nuevos (25 §2 placa, 26 RUC
proveedor); los anexos 21–24 existían desde 2020–2024 pero `fe` no cubría
ninguno, y **la API descartaba en silencio** cualquiera de esos campos si un
cliente los enviaba (laravel-data ignora claves desconocidas).

Regla que ordena todo el bloque: **lo que es del emisor lo configura una vez
y lo inyecta `fe`; lo que es de la transacción lo manda el cliente en el
payload.** El cliente nunca duplica leyendas del emisor en el JSON (422).

| Anexo | Requisito | Dónde va | Estado |
|---|---|---|---|
| 21 | `<agenteRetencion>` nº resolución (≤8 dígitos, sin ceros a la izq.) + "Contribuyente Especial" en RIDE | `infoTributaria` tras `dirMatriz`; `contribuyenteEspecial` en el bloque info* | ✅ 2026-09-20 |
| 22 | `<contribuyenteRimpe>` leyenda literal RIMPE / Negocio Popular | `infoTributaria` tras `agenteRetencion` | ✅ 2026-09-20 |
| 23 | `<codigoAuxiliar>` Tabla 31 (materiales de construcción) | `detalle` tras `codigoPrincipal` | ✅ 2026-09-20 (cierra también 25 §1) |
| 24 | `campoAdicional nombre="Gran Contribuyente"` | `infoAdicional` (factura, liquidación, NC, ND) | ✅ 2026-09-22 |
| 25 | §1 `codigoAuxiliar` H492001/H492002 · §2 `<placa>` Tabla 33 | `detalle` · `infoFactura` tras `moneda` | ✅ 2026-09-22 |
| 26 | `campoAdicional nombre="RUC Proveedor"` | `infoAdicional` | ✅ §13 |
| — | Guardia: 422 ante claves desconocidas en todo el payload | DTOs (`prepareForPipeline`) | ✅ 2026-09-22 |

Cada anexo cierra con código + tests en `fe` y el contrato en
`docs/openapi.yaml`.

### ✅ Registro §14 — Anexo 21: Agente de retención (+ contribuyente especial) (2026-09-20)

Infraestructura compartida por los anexos 21, 22 y 24, ya montada:

- **`LeyendasEmisor`** (value object): normaliza y valida las designaciones
  (`agenteRetencion` numérico ≤8 dígitos, ceros a la izquierda fuera;
  `contribuyenteEspecial` alfanumérico 3–13). Cadena vacía = no designado.
- **`contribuyentes`**: columnas `agente_retencion_resolucion` y
  `contribuyente_especial_resolucion`; `Contribuyente::leyendasEmisor()`.
- **`EmisionEnCurso`** lleva `leyendas` (por defecto ninguna, así los tests
  de pipeline existentes no cambian); ambos flujos (síncrono y job) las
  pasan desde el contribuyente.
- **Etapa `AgregarLeyendasEmisor`** en el pipeline, antes de
  `AgregarRucProveedor`, con `rechazarSiVieneEnElPayload()` enganchada en
  `EmitirComprobanteRequest`: mismo criterio que el RUC del proveedor.
- **DTOs**: `InfoTributariaData::agenteRetencion` (último tag, tras
  `dirMatriz`). `contribuyenteEspecial` vive en la nueva base abstracta
  `BloqueInfoData` de los seis bloques info*, y cada uno lo emite donde lo
  pone su formato: justo antes de `obligadoContabilidad` en cinco tipos y
  justo después en la guía de remisión. `ComprobanteData::bloqueInfo()`
  da acceso genérico (lo usa la etapa y el RIDE).
- **RIDE** (`base.blade.php`, caja del emisor): "Contribuyente Especial
  Nro." y "Agente de Retención Resolución No.", como el ejemplo 2 del anexo.
- **Entrada**: Form Requests nuevos (`ActualizarConfiguracionRequest`,
  `AprovisionarContribuyenteRequest`, `ActualizarContribuyenteRequest`)
  con el trait `ValidaLeyendasEmisor`; de paso los tres controladores
  dejan la validación inline. Panel: bloque "Designaciones del SRI" en
  `Configuracion.vue`. Resource de partner expone
  `agenteRetencionResolucion` / `contribuyenteEspecialResolucion`.
- **Tests**: `LeyendasEmisorTest` (orden de tags en los seis tipos,
  XML idéntico sin designaciones, rechazo en payload, roundtrip parser,
  RIDE, normalización); endpoint (leyendas en el XML emitido + 422 si
  vienen en el payload); partner (configurar, borrar con null, formatos
  inválidos, aprovisionar); panel (guardar, mostrar, rechazar).
- **Hallazgo**: el Anexo 21 sigue diciendo "entre `<regimenMicroempresas>`
  y `</infoTributaria>`"; esa etiqueta se derogó con el RIMPE (v2.21). El
  orden real es `dirMatriz → agenteRetencion → contribuyenteRimpe`
  (Anexo 22 lo confirma: "entre `<agenteRetencion>` y `</infoTributaria>`").
- Pendiente operativo: `php artisan migrate` en cada entorno.

### ✅ Registro §14 — Anexo 22: RIMPE (2026-09-20)

Montado sobre la infraestructura del Anexo 21, sin piezas nuevas de
arquitectura:

- **`RegimenRimpe`** (enum): valor = clave de API/BD (`rimpe`,
  `negocio_popular`); `leyenda()` devuelve el texto literal de la ficha
  ("CONTRIBUYENTE RÉGIMEN RIMPE", 27 caracteres; "CONTRIBUYENTE NEGOCIO
  POPULAR - RÉGIMEN RIMPE", 45). Los tests fijan la longitud exacta para
  que nadie "corrija" un espacio o una tilde.
- Columna `regimen_rimpe` (cast al enum, null = régimen general);
  `LeyendasEmisor::regimenRimpe` + `leyendaRimpe()`;
  `InfoTributariaData::contribuyenteRimpe` cierra el bloque tras
  `agenteRetencion` (o tras `dirMatriz` si el emisor no es agente de
  retención); rechazo en payload; RIDE: leyenda en negrita al pie de la
  caja del emisor (ejemplos 3 y 5 del anexo).
- Panel: select "Régimen RIMPE" con la leyenda resultante bajo el campo;
  el select manda `''` para "no aplica" y `fe` lo guarda como null.
- API de partner: `regimen_rimpe` en aprovisionar/actualizar y
  `regimenRimpe` en el resource; OpenAPI actualizado.

### ✅ Registro §14 — Anexo 23: código auxiliar (materiales de construcción) (2026-09-20)

Primer anexo de la otra familia: **dato de la transacción**, lo manda el
cliente en el payload y `fe` lo emite tal cual. Cierra de paso el
Anexo 25 §1 (transporte comercial), que usa el mismo campo con otros
códigos.

- `DetalleData` gana el segundo par de códigos: `codigoAuxiliar`
  (factura, liquidación) y `codigoAdicional` (nota de crédito), emitidos
  justo tras `codigoPrincipal`/`codigoInterno`, antes de `descripcion`.
  Cada tipo emite solo su par; sin valor no hay tag.
- **Hallazgo**: el Anexo 23 dice "comprobantes de venta y documentos
  complementarios … en el campo `<codigoAuxiliar>`", pero el formato
  XML de la nota de crédito no tiene ese tag: su segundo código se
  llama `<codigoAdicional>`. Se documenta el mapeo en OpenAPI.
- El contenido **no se valida** en `fe`: la ficha da la tabla de
  códigos, pero el campo es alfanumérico libre de 25 en el XSD y el SRI
  lo audita después. Validarlo aquí obligaría a redesplegar `fe` cada
  vez que el SRI amplíe la tabla.
- Builders de prueba: `payload_factura(codigoAuxiliar:)`,
  `payload_nota_credito(codigoAdicional:)`,
  `payload_liquidacion(codigoAuxiliar:)`. Tests: `CodigoAuxiliarTest`
  (posición del tag por tipo, ausencia sin valor, roundtrip) y endpoint.
- OpenAPI: Tablas 31 y 32 transcritas como referencia en la descripción
  del payload.

### ✅ Registro §14 — Catálogo de códigos auxiliares (2026-09-22)

Respuesta a "¿validamos los códigos de la Tabla 31 como los únicos
permitidos?". **No**, y la razón vale para cualquier tabla futura:

- `codigoAuxiliar` **no es un campo de estos anexos**: es el código
  auxiliar de uso general del emisor (barras, SKU). Los ejemplos de la
  ficha en todos los formatos XML son `1234D56789-A`, `SER003`, `001`,
  `0011`. Los Anexos 23 y 25 §1 lo sobrecargan, no lo reservan. Cerrarlo
  rompería a todo cliente que lo use para su código de barras.
- Y más de fondo: **`fe` no puede saber cuándo la regla aplica**. La
  obligación es por ítem ("cada ítem que corresponda a la actividad"), no
  por emisor —una ferretería vende cemento y herramientas—, así que una
  validación no distingue "faltó el código" de "no aplica", y no detecta
  el caso que importa (ítem regulado sin código).

En su lugar, el catálogo como **dato**: `GET /api/v1/catalogos` y
`GET /api/v1/catalogos/codigos-auxiliares`.

- `App\Sri\Catalogos\CodigosAuxiliares`: fuente única de las Tablas 31
  (18 códigos) y 32 (2), con anexo, tabla, base legal, fecha de
  obligatoriedad y **`tagXml` por tipo de comprobante** — el dato que
  evita la trampa del Anexo 23 (la NC llama `codigoAdicional` a lo que la
  factura llama `codigoAuxiliar`).
- **Público y cacheable**: son datos de una norma publicada, sin nada del
  contribuyente; un cliente puede cargarlo antes de tener credenciales. `ETag`
  + `max-age=86400`; revalidar con `If-None-Match` devuelve 304.
- OpenAPI deja de transcribir la tabla a mano (duplicación que ya podía
  divergir) y remite al endpoint.
- **Hallazgo**: la ficha no cita resolución para los códigos de transporte
  (§1); la `NAC-DGERCGC26-00000024` respalda solo el §2 (placa). El
  catálogo devuelve `baseLegal: null` ahí en vez de inventarla.
- De paso: `DocsTest` ahora **parsea** el YAML del spec. Se editaba a mano
  y ningún test detectaba que dejara de ser válido —se rompió al añadir
  este endpoint (coma sin comillas en un mapa inline) y la suite seguía en
  verde—; el visor de docs habría quedado en blanco en producción.

### ✅ Registro §14 — Anexo 24: Gran Contribuyente (2026-09-22)

Último de la familia "dato del emisor": misma etapa
`AgregarLeyendasEmisor`, pero el destino es `infoAdicional`, no un tag
propio.

- **Formato resuelto con el Ejemplo 1 del anexo** (pág. 132): la
  especificación dice que el atributo `nombre` lleva «la leyenda "Gran
  Contribuyente" y el número de resolución», lo que se leía como que
  ambos van en el atributo. El ejemplo lo aclara:
  `<campoAdicional nombre="Gran Contribuyente">NAC-GCFOIOC21-00000868-E</campoAdicional>`
  — nombre = leyenda, contenido = resolución. Idéntico a "RUC Proveedor".
- **Alcance por tipo**: el anexo lo exige en «comprobantes de venta, notas
  de crédito y notas de débito». Se emite en factura, **liquidación de
  compra** (es comprobante de venta, Reglamento de Comprobantes de Venta
  art. 1), nota de crédito y nota de débito; **no** en retención ni guía
  de remisión. Corrige el boceto inicial de §14, que decía "solo factura,
  NC y ND".
- Columna `gran_contribuyente_resolucion` (300, el tope del campo
  adicional); formato alfanumérico con guiones (el ejemplo los lleva).
- **Refactor de paso**: el "añadir campo adicional si no está, con el tope
  de 15 del esquema" vivía dentro de `AgregarRucProveedor`. Se subió a
  `ComprobanteData::agregarCampoAdicional()` / `tieneCampoAdicional()`,
  que ahora usan las dos etapas; el segundo caso lo habría duplicado.
- Orden resultante en `infoAdicional`: los campos del emisor, luego
  "Gran Contribuyente", luego "RUC Proveedor" (hay test).
- RIDE: sale solo, por el bloque de información adicional que ya existía.

### ✅ Registro §14 — Anexo 25 §2: placa del vehículo (2026-09-22)

Segundo de los dos requisitos realmente nuevos de la ficha 2.34 (el otro
es el 26, ya en producción). **Dato de la transacción**, como el Anexo 23:
viaja en el payload.

- `Placa` (value object, como `Ruc`/`Secuencial`): normaliza a mayúsculas,
  quita espacios y guiones y **rellena con el cero** de la Tabla 33 cuando
  la placa trae tres dígitos (`abc-123` → `ABC0123`). Esa regla la aplica
  el servicio: es formato del SRI, no algo que el integrador deba recordar.
- `InfoFacturaData::placa` (opcional, con `ValueObjectCast`), emitida tras
  `moneda`. La ficha la ubica «entre los tags moneda y formas de pago»;
  nuestro formato de factura no emite `pagos`, así que cierra el bloque.
- Validación estricta `^[A-Z]{3}[0-9]{4}$` tras normalizar, con 422 y un
  mensaje que cita el formato. **Decisión revisable**: la Tabla 33 solo
  contempla tres letras + cuatro dígitos, pero si aparece un operador real
  con una placa fuera de ese patrón (vehículos especiales, diplomáticos)
  el estricto le impide emitir; se relaja en cuanto haya un caso.
- Solo en factura: el anexo habla de las facturas que la operadora emite a
  sus clientes. La `placa` de la guía de remisión es otro campo, con otro
  formato (texto libre ≤20), y no se toca — hay test que lo fija.

#### La placa y el RIDE — la ficha NO la exige impresa (revisado 2026-09-23)

Pregunta que surgió al implementar el ticket de un cliente: ¿hay que
imprimir la placa en la representación impresa? **No.**

- **Anexo 25 §2.1 habla solo del XML**: «Para ello se deberá incluir el tag
  placa en la estructura del XML, entre los tags moneda y formas de pago».
  Ni una palabra sobre el RIDE.
- **Argumento interno de la propia ficha, que es el decisivo.** Los anexos
  que quieren el dato impreso traen su propio ejemplo de formato RIDE:

  | Anexo | Requisito | ¿Ejemplo de formato RIDE? |
  |---|---|---|
  | 21 | Agente de retención | ✅ Ejemplo 2 |
  | 22 | RIMPE | ✅ Ejemplos 3 y 5 |
  | 23 | Código auxiliar (construcción) | ❌ |
  | 24 | Gran contribuyente | ✅ Ejemplo 2 |
  | **25** | **Código auxiliar + placa** | ❌ |
  | 26 | RUC del proveedor | ✅ Ejemplo 2 |

  El SRI dibujó dónde va cada dato en el RIDE exactamente para los cuatro
  que quiere impresos, y no lo hizo para los dos que son datos de la
  transacción. No es un olvido: es el patrón del documento.
- **§9.19 lo permite igualmente**: «Se podrán imprimir datos adicionales en
  el RIDE conforme lo requiera el contribuyente».

Las coberturas de la resolución NAC-DGERCGC26-00000024 (origen del
requisito, nota al pie 17 de la ficha) dicen todas «el campo *placa* de la
factura electrónica» y ninguna menciona la representación impresa.
*Límite de la revisión:* no se pudo leer el articulado literal de la
resolución —el PDF del SRI es un escaneo sin texto extraíble— así que esto
se apoya en la ficha más fuentes secundarias coincidentes.

**Decisión (2026-09-23): se imprime en el RIDE PDF de `fe`**
(`ride/factura.blade.php`, cuarta celda del bloque del comprador, solo si
la factura la lleva). Un cliente que imprima su propio ticket debe
imprimirla también: el ticket y el PDF del mismo comprobante no pueden
decir cosas distintas.

Cuesta una línea, solo en facturas de operadoras, y le identifica el
servicio al pasajero. Si algún día estorba, se puede quitar
del RIDE y del ticket sin ningún riesgo de cumplimiento — pero de los
dos, no de uno.

Tests en `PlacaTest`: aparece en el RIDE cuando la factura la lleva, y no
se dibuja la celda cuando no.

**Dos confirmaciones que trajo la misma revisión** (notas del Anexo 2),
válidas para cualquier representación impresa:

- «El número de la clave de acceso corresponde al número de autorización»
  → imprimir la clave como número de autorización en el esquema offline.
- «Los RIDE que se descarguen del portal web del SRI contendrán hora y
  fecha de autorización, dicha información **no es obligatoria** registrarla
  en el RIDE generado por los emisores» → la fecha de autorización es
  opcional en el RIDE y en cualquier ticket.

### ✅ Registro §14 — Guardia contra el descarte silencioso (2026-09-22)

Cierra la §14 atacando el problema de fondo que destapó la revisión: **la
API descartaba en silencio cualquier clave que el DTO no declarase**.
laravel-data las ignora, así que un `codigoAusiliar` mal tecleado —o un
campo del SRI aún no soportado— desaparecía sin aviso y el comprobante se
autorizaba incompleto; el integrador creía cumplir y el fallo salía en una
auditoría meses después. Así llevábamos años con los Anexos 21-25.

- Trait `RechazaClavesDesconocidas` en `app/Sri/Data/Concerns/`: compara
  las claves del payload contra las propiedades públicas del DTO (por
  reflexión, así que no hay lista que mantener) y lanza `DatoInvalido` con
  las desconocidas **y las admitidas**, para distinguir errata de campo no
  soportado. El nombre del bloque se deriva de la clase (`InfoFacturaData`
  → «infoFactura»).
- **Enganche**: al final de `prepareForPipeline` de cada DTO, cuando los
  wrappers `{detalles: {detalle: X}}` ya están normalizados. La recursión
  sale gratis —laravel-data invoca el de cada DTO anidado—, así que cubre
  todo el árbol (raíz, info*, detalle, impuesto, totalImpuesto, pago,
  motivo, destinatario, campoAdicional) sin duplicar el conocimiento de
  los wrappers en un walker aparte.
- **Excepción explícita**: `infoTributaria.codDoc` se acepta y se descarta
  (`clavesIgnoradas()`), porque viene en el formato del SRI, muchos
  integradores lo envían y la ficha manda derivarlo del tipo. Sin esta
  excepción la guardia habría roto a todo el que lo manda.
- Verificado que no rompe lo existente: el payload real de un cliente en producción encaja
  exactamente con los DTOs, y hay test de que el XML que genera el sistema
  se relee con la guardia activa (el RIDE se produce releyendo el XML
  almacenado; un falso positivo habría roto la descarga de RIDE de
  comprobantes ya emitidos).
- **Cambio de contrato**: documentado en `docs/openapi.yaml` con su fecha.
