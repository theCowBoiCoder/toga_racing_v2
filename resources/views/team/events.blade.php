@extends('team.layout')
@section('title', 'Race events')
@section('heading')UPCOMING <em>EVENTS.</em>@endsection
@section('intro')<p>Tell the team when you can race. Your answers here and in Discord are the same.</p>@endsection
@section('content')
    @forelse($events as $event)
        @php $answered = $event->responses->whereIn('race_event_slot_id', $event->slots->modelKeys())->count(); @endphp
        <article class="team-card team-row">
            <div>
                <span class="team-badge {{ $event->acceptsResponses() ? 'team-badge-open' : '' }}">{{ $event->acceptsResponses() ? 'Open for responses' : 'Responses closed' }}</span>
                <h2><a href="{{ route('team.events.show', $event) }}">{{ $event->name }}</a></h2>
                <p>{{ $event->simulator }} · {{ $event->raceTypeLabel() }} · {{ $event->track }} · {{ $event->classes->pluck('name')->implode(', ') }}</p>
                @if($event->acceptsResponses() && $event->response_deadline_at)<p>Respond by @include('team.time', ['at' => $event->response_deadline_at])</p>@endif
            </div>
            <p><b>{{ $answered }} of {{ $event->slots->count() }}</b> answered<br>First date @include('team.time', ['at' => $event->slots->first()->starts_at])</p>
        </article>
    @empty
        <div class="team-card"><h2>Nothing to answer right now</h2><p>New events appear here and in Discord when a manager publishes them.</p></div>
    @endforelse
@endsection
