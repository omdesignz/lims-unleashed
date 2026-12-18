@php
    try {
        $whiteLabelSettings = app(\App\Settings\GeneralSettings::class);
        $whiteLabelAppName = $whiteLabelSettings->app_name ?: config('app.name', 'LIMS Unleashed');
        $whiteLabelLogoUrl = $whiteLabelSettings->app_logo_url ?: null;
        $brandThemeCss = \App\Support\BrandTheme::css($whiteLabelSettings);
    } catch (\Throwable) {
        $whiteLabelAppName = config('app.name', 'LIMS Unleashed');
        $whiteLabelLogoUrl = null;
        $brandThemeCss = '';
    }
@endphp
<!DOCTYPE html>
<html lang="pt-AO" class="h-full">
<head>
    <meta charset="utf-8" />
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <link rel="preload" as="font" type="font/woff2" href="{{ Vite::asset('resources/fonts/tasa-orbiter/tasa-orbiter-latin-wght-normal.woff2') }}" crossorigin>
    <link rel="preload" as="font" type="font/woff2" href="{{ Vite::asset('resources/fonts/geist-mono/geist-mono-latin-wght-normal.woff2') }}" crossorigin>
    <meta name="application-name" content="{{ $whiteLabelAppName }}">
    <meta name="theme-color" content="#ffffff">
    <meta name="passkeys-authentication-options-url" content="{{ route('passkeys.authentication_options') }}">
    <meta name="passkeys-login-url" content="{{ route('passkeys.login') }}">
    <title>{{ $whiteLabelAppName }}</title>
    @if($whiteLabelLogoUrl)
        <link rel="icon" href="{{ $whiteLabelLogoUrl }}">
    @else
        <link rel="icon" type="image/svg+xml" href="/brand/favicon.svg">
        <link rel="icon" type="image/png" sizes="32x32" href="/brand/icons/favicon-32.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/brand/icons/apple-touch-icon.png">
    @endif
    <script>
        (function () {
            try {
                // Plano is light by default; dark is an explicit, remembered choice.
                var saved = @js(data_get($page, 'props.auth.user.theme'));
                var theme = saved === 'light' || saved === 'dark' ? saved : window.localStorage.getItem('theme');
                var dark = theme === 'dark';

                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.dataset.theme = dark ? 'dark' : 'light';
                document.querySelector('meta[name="theme-color"]').setAttribute('content', dark ? '#061f46' : '#ffffff');
            } catch (error) {
                // Theme boot should never block the application shell.
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- The laboratory's own colours over the default palette; built from validated hex values only. --}}
    <style id="brand-theme">{!! $brandThemeCss !!}</style>
    @inertiaHead
</head>
<body class="h-full">
@inertia
</body>
</html>
