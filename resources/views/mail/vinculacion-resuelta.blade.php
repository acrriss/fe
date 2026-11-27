<x-mail::message>
@if ($aprobada)
# Vinculación aprobada

**{{ $razonSocial }}** (RUC {{ $ruc }}) aprobó tu solicitud. Desde ahora puedes emitir comprobantes a su nombre con la cabecera `X-Contribuyente`, y sus emisiones consumen la cuota de tu cuenta.
@else
# Vinculación rechazada

**{{ $razonSocial }}** (RUC {{ $ruc }}) rechazó tu solicitud de vinculación. Si fue un error, puedes volver a solicitarla.
@endif

<x-mail::button :url="$url">
Ver mis vinculaciones
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
