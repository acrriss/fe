<x-mail::message>
# {{ $titulo }}

{{ $mensaje }}.

@if ($agotada)
Las emisiones nuevas se rechazarán hasta que empiece el próximo mes. Si necesitas seguir emitiendo antes, cambia a un plan con más comprobantes.
@else
Cuando llegues al 100 % no podrás emitir hasta el próximo mes. Si crees que no te alcanzará, cambia a un plan con más comprobantes.
@endif

<x-mail::button :url="$url">
Ver mi consumo
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
