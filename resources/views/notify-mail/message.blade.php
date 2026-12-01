<x-mail::message>
{!! $html !!}

<x-mail::subcopy>
Sent by Dot.Notify for {{ $company ?? 'your company' }}@if ($platform) from {{ $platform }}@endif. Dot.Notify sends the messages a company sets up for the Dot apps it uses.
@if ($unsubscribeUrl !== '')
[Stop these emails]({{ $unsubscribeUrl }})
@endif
</x-mail::subcopy>
</x-mail::message>
