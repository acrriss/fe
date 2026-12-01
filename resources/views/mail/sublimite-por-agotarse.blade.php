<x-mail::message>
# {{ $titulo }}

{{ $mensaje }}.

@if ($agotado)
Sus emisiones nuevas se rechazan (429) aunque tu cuota mensual tenga espacio; tus demás contribuyentes siguen emitiendo con normalidad. Si debe seguir emitiendo este mes, súbele el sublímite (`limite_mensual`) desde la API.
@else
Al llegar al 100 % no podrá emitir hasta el próximo mes, aunque tu cuota mensual tenga espacio. Si crees que no le alcanzará, súbele el sublímite (`limite_mensual`) desde la API.
@endif

<x-mail::button :url="$url">
Ver mis contribuyentes
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
