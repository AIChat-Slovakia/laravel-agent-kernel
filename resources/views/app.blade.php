<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Read by raw fetch() calls (e.g. dashboard chat) for the X-CSRF-TOKEN header. --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        @if (request()->routeIs('onboarding'))
            {{-- Noindexed (see NoIndex middleware), so this is hygiene only: a
                 real title/description/canonical for anyone who screenshots or
                 shares the raw URL while signed out, not an indexation fix. --}}
            <title inertia>Get started - Selzee</title>
            <meta name="description" content="Start your Selzee AI content team. Tell it about your business once and it plans, produces, and ships ad creative with real UGC creators or AI.">
            <link rel="canonical" href="{{ url('/onboarding') }}">
        @else
            <title inertia>{{ config('app.name', 'Selzee') }}</title>
        @endif

        <!-- Favicon -->
        @include('partials.favicon')

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Archivo+Black&family=Inter:wght@400;500;600;700&family=Instrument+Serif:ital@0;1&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
