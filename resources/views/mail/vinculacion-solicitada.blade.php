<x-mail::message>
# Solicitud de vinculación

**{{ $partner }}** solicita emitir comprobantes electrónicos a nombre de **{{ $razonSocial }}**.

Si la apruebas, sus emisiones se firmarán con tu certificado y consumirán la cuota de {{ $partner }}. Apruébala solo si reconoces al proveedor (por ejemplo, tu sistema de punto de venta).

<x-mail::button :url="$url">
Revisar la solicitud
</x-mail::button>

Si no reconoces esta solicitud, recházala desde Configuración en tu panel.

{{ config('app.name') }}
</x-mail::message>
