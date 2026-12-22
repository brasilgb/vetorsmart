<!DOCTYPE html>
<html lang="pt-BR">
    {{-- Shell of the field app. The phone keeps this page to open offline: never print company or user data here. --}}
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#0B1220">
        <meta name="robots" content="noindex">
        <title>Meu dia · VetorSmart</title>
        <link rel="manifest" href="{{ route('field.manifest', absolute: false) }}">
        <link rel="icon" href="/images/vetor-smart-favicon-32.png?v=2" type="image/png" sizes="32x32">
        <link rel="apple-touch-icon" href="/images/campo-apple-180.png" sizes="180x180">
        <meta name="apple-mobile-web-app-title" content="Campo">
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/field/main.tsx'])
    </head>
    <body class="vs-light bg-vs-surface font-sans text-vs-text antialiased">
        <div id="field-app"></div>
        <noscript>Ative o JavaScript para usar o aplicativo de campo.</noscript>
    </body>
</html>
