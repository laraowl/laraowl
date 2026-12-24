LaraOwl / {!! $project !!}
{!! $heading !!}

{!! $summary !!}

@foreach($metrics as $label => $value)
{!! $label !!} — {!! $value !!}
@endforeach

Open in LaraOwl <{!! $details !!}>
