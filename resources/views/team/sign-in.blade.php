@extends('team.layout')
@section('title', 'Team sign in')
@section('heading')TEAM <em>SIGN IN.</em>@endsection
@section('intro')<p>Race events and availability are for current Toga Racing drivers and managers.</p>@endsection
@section('content')
    <div class="team-card team-card-narrow">
        <h2>Continue with Discord</h2>
        <p>We check your roles in the team’s Discord server each time you open a page. Nothing is posted on your behalf.</p>
        <a class="button" href="{{ route('discord.login', ['return' => 'team']) }}">Sign in with Discord →</a>
    </div>
@endsection
