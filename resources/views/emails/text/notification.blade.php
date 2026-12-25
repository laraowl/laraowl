{!! filled($section ?? null) ? "LaraOwl / $section" : "LaraOwl" !!}

{!! $heading !!}

@foreach($introLines as $line)
{!! $line !!}

@endforeach
@foreach($metrics ?? [] as $label => $value)
{!! $label !!} — {!! $value !!}
@endforeach
@if(!empty($stackTrace))

{!! $stackTrace !!}
@endif
@isset($actionText, $actionUrl)

{!! $actionText !!} <{!! $actionUrl !!}>
@endisset
@foreach($outroLines ?? [] as $line)

{!! $line !!}
@endforeach
@if(!empty($salutation))

{!! $salutation !!}
@endif

@include('emails.copyright')
