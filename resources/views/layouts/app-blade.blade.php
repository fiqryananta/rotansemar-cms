<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Tema sengaja selalu terang supaya latar halaman tetap putih,
             termasuk saat OS dalam mode gelap. --}}
        <style>
            html {
                background-color: #ffffff;
                color-scheme: light;
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts
        @vite(['resources/css/app.css'])
        <title>{{ isset($title) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}</title>
    </head>
    <body class="min-h-screen bg-white font-sans antialiased">
        @yield('content')
    </body>
</html>
