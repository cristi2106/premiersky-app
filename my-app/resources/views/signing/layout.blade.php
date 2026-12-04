{{-- Standalone layout for the public signing pages. Deliberately NOT the
     Inertia app shell: no admin JS, no shared props, no Ziggy route list. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no">
    <meta name="theme-color" content="#ffffff">
    <title>@yield('title', __('signing.agreement')) · {{ __('signing.brand') }}</title>
    @vite(['resources/css/signing.css', 'resources/js/signing.js'])
</head>
<body class="sg-body">
    <header class="sg-header">
        <img src="/images/logo.png" alt="{{ __('signing.brand') }}" class="sg-logo">
    </header>

    <main class="sg-main">
        @yield('content')
    </main>

    <footer class="sg-footer">
        @unless (View::hasSection('hide_footer_contact'))
        <p>{{ __('signing.contact', ['email' => __('signing.contact_email'), 'phone' => implode(' · ', __('signing.contact_phones'))]) }}</p>
        @endunless
        <p class="sg-footer-legal">&copy; {{ now()->year }} {{ __('signing.brand') }}</p>
    </footer>
</body>
</html>
