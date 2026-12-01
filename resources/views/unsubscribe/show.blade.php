{{-- EA-3: unsubscribe from a company's emails. Same gate page as the entitlement screens: one heading, one sentence,
     one primary action, a quiet secondary choice. Shows the company and the kind of notice only, never the address. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dot-roboto">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex">
    <title>{{ $done ? 'Unsubscribed' : 'Stop these emails' }} · Dot.Notify</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16x16.png') }}">
    <script src="{{ asset('js/notify-shell.js') }}"></script>
    <link rel="preload" href="{{ asset('dot-ui/fonts/roboto/roboto-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('dot-ui/css/dot-roboto.min.css') }}">
    <link rel="stylesheet" href="{{ asset('dot-ui/css/dot-type.min.css') }}">
    @vite(['resources/css/notify.css'])
</head>
<body class="nf-gate-page">
    <main class="nf-gate">
        <header class="nf-gate-top">
            <img class="nf-gate-logo nf-logo-light" src="{{ asset('images/logo.png') }}" alt="Dot.Notify" width="1181" height="886">
            <img class="nf-gate-logo nf-logo-dark" src="{{ asset('images/logo-light.png') }}" alt="Dot.Notify" width="1181" height="886">
        </header>

        @php($what = $label === 'these' ? 'these emails' : '“'.$label.'” emails')
        <section class="nf-slip nf-gate-slip" aria-labelledby="unsub-title">
            @if ($done)
                <h1 class="nf-gate-title" id="unsub-title" tabindex="-1" autofocus>You're unsubscribed</h1>
                <p class="nf-gate-body" role="status">
                    @if ($done === 'company')
                        You will get no more emails from {{ $company }} through Dot.Notify.
                    @else
                        You will get no more of {{ $what }} from {{ $company }}.
                    @endif
                    Security notices about your account still reach you.
                </p>
            @else
                <h1 class="nf-gate-title" id="unsub-title">Stop these emails?</h1>
                <p class="nf-gate-body">You get {{ $what }} from {{ $company }} through Dot.Notify. Choose what to stop. Security notices about your account always reach you.</p>
                <form method="POST" action="{{ $action }}" class="nf-gate-actions">
                    <button type="submit" class="nf-primary" data-primary-action>Stop {{ $what }}</button>
                    <button type="submit" name="scope" value="company" class="nf-linkbtn">Stop every email from {{ $company }}</button>
                </form>
            @endif
        </section>
    </main>
</body>
</html>
