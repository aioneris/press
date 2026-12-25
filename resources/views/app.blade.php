<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Server-rendered head first (when SSR runs), so the fallback title is only printed when SSR did not provide one. --}}
        @inertiaHead
        @if (empty($__inertiaSsrResponse) || ! str_contains($__inertiaSsrResponse->head, '<title'))
            <title inertia>{{ $seo['title'] ?? config('app.name', 'Laravel') }}</title>
        @endif
        @isset($seo)
            @include('partials.seo')
        @endisset

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @if (! empty($themeCss))
            {{-- Website theme tokens (validated; see App\Services\Design\ThemeCss). --}}
            <style id="site-theme">{!! $themeCss !!}</style>
        @endif
        @if (! empty($customCss))
            {{-- Custom CSS from Design > Custom CSS; last, so it overrides everything (checked by App\Services\Design\CustomCss). --}}
            <style id="site-custom-css">{!! $customCss !!}</style>
        @endif
        @if (! empty($customCssFull))
            {{-- The same with what it fetches, switched on by resources/js/lib/custom-css.ts on pages without fields. --}}
            <style id="site-custom-css-full" media="not all">{!! $customCssFull !!}</style>
        @endif
    </head>
    <body class="font-sans antialiased">
        @inertia
        @include('partials.impersonation')
    </body>
</html>
