@php
    $copy = $errorCopy ?? __('errors.'.$errorStatus);
    $portal = request()->is('portal', 'portal/*');
@endphp
<!DOCTYPE html>
<html lang="pt-AO">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#061f46">
        <meta name="robots" content="noindex">
        <title>{{ $copy['title'] }} · {{ config('app.name') }}</title>
        <link rel="icon" type="image/svg+xml" href="/brand/favicon.svg">
        {{-- The fallback must render without Vite, database settings or JavaScript. --}}
        <style>
            @font-face { font-family: "TASA Orbiter"; src: url("/brand/fonts/tasa-orbiter-latin-wght-normal.woff2") format("woff2-variations"); font-weight: 400 800; font-display: swap; }
            @font-face { font-family: "Geist Mono"; src: url("/brand/fonts/geist-mono-latin-wght-normal.woff2") format("woff2-variations"); font-weight: 400 700; font-display: swap; }
            :root { --paper: #ffffff; --ink: #061f46; --action: #0757b5; }
            * { box-sizing: border-box; margin: 0; }
            body { display: grid; grid-template-rows: auto 1fr; font: 1rem/1.5 "TASA Orbiter", "Segoe UI", sans-serif; min-height: 100vh; min-height: 100dvh; background: var(--paper); color: var(--ink); overflow-wrap: anywhere; }
            header { display: flex; align-items: center; gap: 16px; padding: 16px 48px; border-bottom: 1px solid color-mix(in srgb, var(--ink) 20%, var(--paper)); }
            main { margin: auto; width: min(100% - 40px, 36rem); padding-block: 48px; }
            .code { font: 500 .875rem/1.5 "Geist Mono", monospace; color: var(--action); }
            h1 { font-size: 2rem; letter-spacing: -.025em; line-height: 1.2; margin-block: 8px 16px; text-wrap: balance; }
            nav { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 24px; }
            a { display: inline-flex; min-height: 48px; align-items: center; justify-content: center; border: 1px solid var(--ink); padding: 8px 16px; color: var(--ink); font-size: .875rem; font-weight: 600; text-decoration: none; }
            a:first-child { border-color: var(--action); background: var(--action); color: var(--paper); }
            a:hover { border-color: var(--ink); background: var(--ink); color: var(--paper); }
            a:focus-visible { outline: 2px solid var(--action); outline-offset: 4px; }
            @media (width < 30rem) { header { padding: 12px 20px; } main { margin-block: 0; } h1 { font-size: 1.5rem; } a { width: 100%; } }
        </style>
    </head>
    <body data-error-page="vap">
        <header>
            <img src="/brand/svg/VAP_Small_Black.svg" alt="VAP Sistemas" width="76" height="32">
            <strong>{{ config('app.name') }}</strong>
        </header>
        <main>
            <p class="code">Erro {{ $errorStatus }}</p>
            <h1>{{ $copy['title'] }}</h1>
            <p>{{ $copy['description'] }}</p>
            <nav aria-label="Continuar">
                @isset($copy['action'])
                    <a href="{{ $copy['action']['url'] }}">{{ $copy['action']['label'] }}</a>
                @else
                    <a href="{{ url($portal ? '/portal/home' : '/') }}">Ir para o início</a>
                    <a href="{{ url($portal ? '/portal/login' : '/login') }}">Iniciar sessão</a>
                @endisset
            </nav>
        </main>
    </body>
</html>
