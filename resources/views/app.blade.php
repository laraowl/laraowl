<!DOCTYPE html>
<html
    lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    data-theme="{{ $themeSlug ?? 'default' }}"
    data-appearance="{{ $appearance ?? 'dark' }}"
    @class(['dark' => ($appearance ?? 'dark') === 'dark'])
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="description" content="Laraowl - Advanced Monitoring and Error Tracking for Laravel Applications.">
        <meta name="keywords" content="laravel, monitoring, error tracking, performance, dashboard">
        <meta name="robots" content="noindex, nofollow">

        {{-- Inline script to apply dark/light/system mode before first paint --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "dark" }}';
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                const isDark = appearance === 'dark' || (appearance === 'system' && prefersDark);

                document.documentElement.classList.toggle('dark', isDark);
                document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
            })();
        </script>

        {{-- Active theme CSS tokens rendered server-side to prevent FOUC --}}
        <style id="laraowl-theme">{!! $themeCss ?? '' !!}</style>

        {{-- Base canvas fallback before stylesheet loads --}}
        <style>
            html {
                background-color: var(--background, oklch(1 0 0));
            }

            html.dark {
                background-color: var(--background, oklch(0.145 0 0));
            }
        </style>

        <link rel="icon" type="image/png" href="/logo.png">
        <link rel="apple-touch-icon" href="/logo.png">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
