{!! $text !!}

--
Sent by Dot.Notify for {!! $company ?? 'your company' !!}@if ($platform) from {!! $platform !!}@endif.
@if ($unsubscribeUrl !== '')
Stop these emails: {!! $unsubscribeUrl !!}
@endif
