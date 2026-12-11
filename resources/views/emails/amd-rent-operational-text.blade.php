AMD Rent
{!! $heading !!}

{!! $copy !!}

@foreach($details as $label => $value)
{!! $label !!} — {!! $value !!}
@endforeach
@if($url)

{!! $action !!}
{!! $url !!}
@endif
