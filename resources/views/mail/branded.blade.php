<x-mail::layout :title="$brand['name']">
<x-slot:header>
<x-mail::header :url="config('app.url')">
@if (! empty($brand['logo_url']))
<img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" style="max-height: 48px">
@else
{{ $brand['name'] }}
@endif
</x-mail::header>
</x-slot:header>

# Hello!

@foreach ($introLines as $line)
{{ $line }}

@endforeach
@isset($actionText)
<x-mail::button :url="$actionUrl">{{ $actionText }}</x-mail::button>
@endisset
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
Regards,<br>
{{ $brand['name'] }}

<x-slot:footer>
<x-mail::footer>
{{ $brand['name'] }}@if (! empty($brand['support_email'])), {{ $brand['support_email'] }}@endif

</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
