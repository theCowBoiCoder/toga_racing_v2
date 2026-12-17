@extends('team.layout')
@section('title', 'Manage race events')
@section('kicker', 'TEAM MANAGEMENT')
@section('heading')MANAGE <em>EVENTS.</em>@endsection
@section('intro')<p>Gauge who can race before you commit. Drafts stay private to managers until you publish them.</p>@endsection
@section('content')
    <div class="team-actions"><a class="button" href="{{ route('team.manage.create') }}">New event →</a><a class="button ghost" href="{{ route('team.manage.participation') }}">Participation</a><a class="button ghost" href="{{ route('team.manage.simulators') }}">Simulators</a></div>
    @forelse($events as $event)
        <article class="team-card team-row">
            <div>
                <span class="team-badge team-badge-{{ $event->status->value }}">{{ $event->status->label() }}</span>
                <h2><a href="{{ route('team.manage.show', $event) }}">{{ $event->name }}</a></h2>
                <p>{{ $event->simulator }} · {{ $event->raceTypeLabel() }} · {{ $event->track }} · {{ $event->classes->pluck('name')->implode(', ') }}</p>
            </div>
            <p>{{ $event->slots->count() }} {{ Str::plural('option', $event->slots->count()) }}<br>from {{ $event->formatLocal($event->slots->first()?->starts_at) }}</p>
        </article>
    @empty
        <div class="team-card"><h2>No events yet</h2><p>Create a draft with one or more possible dates to get started.</p></div>
    @endforelse
    {{ $events->links('team.pagination') }}
@endsection
