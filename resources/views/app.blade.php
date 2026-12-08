@php
    $seo = $page['props']['seo'] ?? null;
    $tenant = $page['props']['tenant'] ?? null;
    $brand = $tenant['primary_color'] ?? '#9d174d';
    $brand2 = $tenant['secondary_color'] ?? '#f9a8d4';
    // The staff pages (the sign-in and the panel) are the staff app: saved to a phone's home screen they open full
    // screen. The members' website and portal never link the staff app.
    $staffApp = str_starts_with((string) ($page['component'] ?? ''), 'Auth/') || request()->is('app', 'app/*');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Core\Support\SiteLanguage::dir(app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    @if ($staffApp)
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#ffffff">
        <link rel="manifest" href="{{ route('staff.manifest') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
    @else
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="{{ $brand }}">
    @endif
    <link rel="icon" type="image/png" href="{{ asset('brand/alopera-gym-icon-64.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('brand/alopera-gym-icon-180.png') }}">
    {{-- Rendered on the server so search engines and link previews see them without running JavaScript --}}
    @if ($seo)
        <title inertia>{{ $seo['title'] ?? config('app.name') }}</title>
        <meta name="description" content="{{ $seo['description'] ?? '' }}">
        <link rel="canonical" href="{{ $seo['canonical'] ?? url()->current() }}">
        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $seo['title'] ?? '' }}">
        <meta property="og:description" content="{{ $seo['description'] ?? '' }}">
        <meta property="og:url" content="{{ $seo['canonical'] ?? url()->current() }}">
        @if (! empty($seo['image']))<meta property="og:image" content="{{ $seo['image'] }}">@endif
        @foreach ($seo['alternates'] ?? [] as $hreflang => $href)
            <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $href }}">
        @endforeach
        @if (! empty($seo['alternates']['ar']))<link rel="alternate" hreflang="x-default" href="{{ $seo['alternates']['ar'] }}">@endif
        @php($ogLocales = ['ar' => 'ar_OM', 'en' => 'en_US', 'ur' => 'ur_PK'])
        <meta property="og:locale" content="{{ $ogLocales[$seo['locale'] ?? 'ar'] ?? 'ar_OM' }}">
        @foreach (array_keys($seo['alternates'] ?? []) as $other)
            @if ($other !== ($seo['locale'] ?? 'ar') && isset($ogLocales[$other]))<meta property="og:locale:alternate" content="{{ $ogLocales[$other] }}">@endif
        @endforeach
        <meta name="twitter:card" content="summary_large_image">
        @if (! empty($seo['jsonld']))<script type="application/ld+json">{!! json_encode($seo['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>@endif
    @else
        <title inertia>{{ config('app.name') }}</title>
        <meta name="robots" content="noindex">
    @endif
    <style>:root{--brand: {{ $brand }}; --brand-soft: {{ $brand2 }};}</style>
    @routes
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    <x-inertia::head />
</head>
<body class="antialiased">
    <x-inertia::app />
</body>
</html>
