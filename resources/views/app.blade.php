<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }}</title>
    @if ($side === 'tenant' && config('growvia.site.enabled'))
        <meta name="description" content="{{ config('growvia.site.headline') }}">
    @endif
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%2317365D'/><path d='M16 6l2.6 7.4L26 16l-7.4 2.6L16 26l-2.6-7.4L6 16l7.4-2.6z' fill='%23FFC44D'/></svg>">
    @if ($side === 'tenant')
        <link rel="manifest" href="/app.webmanifest">
        <link rel="apple-touch-icon" href="/icon-192.png">
        <meta name="theme-color" content="#17365D">
    @endif
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/main.tsx'])
</head>
<body><div id="root" data-side="{{ $side }}" data-name="{{ config('app.name') }}"></div></body>
</html>
