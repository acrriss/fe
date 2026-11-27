<x-mail::message>
# {{ $titulo }}

{{ $mensaje }}.

@if ($agotada)
La cuota es compartida: las emisiones nuevas de todos tus contribuyentes gestionados se rechazan (429) hasta que empiece el próximo mes. Si necesitas seguir emitiendo antes, amplía la cuota de tu cuenta.
@else
La cuota es compartida por todos tus contribuyentes gestionados: al llegar al 100 % ninguno podrá emitir hasta el próximo mes. Si crees que no te alcanzará, amplía la cuota de tu cuenta.
@endif

<x-mail::button :url="$url">
Ver el consumo
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
