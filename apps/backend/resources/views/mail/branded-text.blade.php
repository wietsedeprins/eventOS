{{ $brandName }}

@foreach ($lines as $line)
{{ $line }}

@endforeach
@if ($actionText && $actionUrl)
{{ $actionText }}: {{ $actionUrl }}

@endif
@foreach ($outro as $line)
{{ $line }}

@endforeach
@if ($footer)
--
{{ $footer }}
@endif
Verzonden via {{ $poweredBy }}
