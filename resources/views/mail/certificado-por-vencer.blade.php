<x-mail::message>
# Tu certificado de firma {{ $cuando }}

El certificado de firma electrónica con el que emites tus comprobantes es válido hasta el **{{ $validoHasta }}**.

Cuando venza, el SRI rechazará tus comprobantes. Renuévalo con tu entidad certificadora y carga el nuevo archivo .p12 en Configuración.

<x-mail::button :url="$url">
Cargar el certificado renovado
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
