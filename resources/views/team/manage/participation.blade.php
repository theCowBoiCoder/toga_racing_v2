@extends('team.layout')
@section('title', 'Participation')
@section('kicker', 'TEAM MANAGEMENT')
@section('heading')TEAM <em>PARTICIPATION.</em>@endsection
@section('intro')<p>What drivers said, who was chosen and who raced. These are recorded separately: being available or selected does not mean someone raced.</p>@endsection
@section('content')
    <form method="get" class="enquiry-form team-card">
        <div class="field-grid">
            <label>Simulator<select name="simulator"><option value="">All</option>@foreach(config('team_events.simulators') as $simulator)<option @selected(($filters['simulator'] ?? '') === $simulator)>{{ $simulator }}</option>@endforeach</select></label>
            <label>Class<select name="class"><option value="">All</option>@foreach($classes as $class)<option @selected(($filters['class'] ?? '') === $class)>{{ $class }}</option>@endforeach</select></label>
            <label>From<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
            <label>To<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
            <label>Driver<select name="driver"><option value="">All</option>@foreach($drivers as $id => $name)<option value="{{ $id }}" @selected(($filters['driver'] ?? '') === (string) $id)>{{ $name }}</option>@endforeach</select></label>
        </div>
        <div class="team-actions">
            <button class="button" type="submit">Show</button>
            <a class="button ghost" href="{{ route('team.manage.participation.export', array_filter($filters)) }}">Export CSV</a>
        </div>
    </form>
    @forelse($events as $event)
        <section class="team-card">
            <h2><a href="{{ route('team.manage.show', $event) }}">{{ $event->name }}</a></h2>
            <p>{{ $event->simulator }} · {{ $event->confirmedSlot ? $event->formatLocal($event->confirmedSlot->starts_at) : 'No date confirmed' }}@unless($event->eligibility_recorded_at) · The team list was not recorded, so drivers who did not answer may be missing.@endunless</p>
            <div class="team-scroll" tabindex="0" role="region" aria-label="Participation for {{ $event->name }}">
                <table class="team-table">
                    <thead><tr><th scope="col">Driver</th><th scope="col">Availability</th><th scope="col">Selection</th><th scope="col">Attendance</th></tr></thead>
                    <tbody>@forelse($rows[$event->id] as $row)<tr><th scope="row">{{ $row['driver'] }}</th><td>{{ $row['availability'] }}</td><td>{{ $row['selection'] }}</td><td>{{ $row['attendance'] }}</td></tr>@empty<tr><td colspan="4">No drivers match.</td></tr>@endforelse</tbody>
                </table>
            </div>
        </section>
    @empty
        <div class="team-card"><h2>No events match</h2><p>Events appear here once their poll has closed. Cancelled events are not included.</p></div>
    @endforelse
    {{ $events->links('team.pagination') }}
@endsection
