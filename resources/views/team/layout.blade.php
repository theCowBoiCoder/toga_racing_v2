<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <title>@yield('title') | Toga Racing</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    @foreach(['site', 'theme', 'team-events'] as $sheet)
        <link rel="stylesheet" href="{{ asset("css/{$sheet}.css") }}?v={{ filemtime(public_path("css/{$sheet}.css")) }}">
    @endforeach
</head>
<body class="team-page">
<header class="header">
    <a class="brand" href="{{ route('home') }}"><img src="{{ asset('images/logo.png') }}" alt=""><span>TOGA RACING</span></a>
    <button class="menu" type="button" aria-label="Toggle menu" aria-expanded="false">☰</button>
    <nav>
        @isset($teamMember)
            <a href="{{ route('team.events') }}">Events</a>
            @if($teamMember->isManager())<a href="{{ route('team.manage.index') }}">Manage</a>@endif
            <form method="post" action="{{ route('discord.logout', ['return' => 'team']) }}" class="team-sign-out">@csrf<button type="submit">Sign out</button></form>
        @endisset
    </nav>
</header>
<main>
    <section class="team-hero">
        <span class="kicker">@yield('kicker', 'TEAM EVENTS')</span>
        <h1>@yield('heading')</h1>
        @yield('intro')
    </section>
    <section class="team-shell">
        @if(session('team_status'))<p class="team-notice" role="status">{{ session('team_status') }}</p>@endif
        @include('partials.form-errors')
        @yield('content')
    </section>
</main>
<footer><div><span class="footer-logo">TOGA RACING</span><p>Precision in Every Turn</p></div><small>© {{ date('Y') }} Toga Racing. All rights reserved.</small></footer>
<script src="{{ asset('js/team-events.js') }}?v={{ filemtime(public_path('js/team-events.js')) }}" defer></script>
</body>
</html>
