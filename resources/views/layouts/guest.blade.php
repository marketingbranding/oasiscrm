<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @include('partials.pwa-head')

        <title>OASIS Marison</title>
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-gray-100">
            <div class="mb-2 text-center">
                <a href="/" class="font-[Helvetica] text-4xl font-black tracking-[-0.08em] text-black">OASIS</a>
                <p class="mt-1 font-[Helvetica] text-xs font-bold uppercase tracking-[0.18em]">Marison CRM</p>
            </div>

            <div class="w-full sm:max-w-md mt-4 border-2 border-black bg-[#f4d28b] px-6 py-5 shadow-[5px_5px_0_0_#000]">
                {{ $slot }}
            </div>
        </div>
        <x-pwa-control />
    </body>
</html>
