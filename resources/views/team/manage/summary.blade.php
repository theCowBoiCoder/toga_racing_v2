@php
    use App\Enums\Availability;
    $best = $summary->best();
@endphp
<section class="team-card" aria-labelledby="summary-heading">
    <h2 id="summary-heading">Who can race</h2>
    <ul class="team-advice">@foreach($summary->advice() as $line)<li>{{ $line }}</li>@endforeach</ul>
    <p>This is a suggestion only. Drivers can pick several classes, so class totals can add up to more than the number of drivers.</p>
</section>
@foreach($summary->slots as $item)
    <section class="team-card">
        <h2>{{ $event->formatLocal($item->slot->starts_at) }} @if($best->has($item->slot->id))<span class="team-badge team-badge-open">{{ $best->count() > 1 ? 'Tied best' : 'Best attended' }}</span>@endif</h2>
        <p>@foreach($event->classes as $class)<span class="team-count"><b>{{ $class->name }}</b> {{ $item->classCount($class->id, Availability::Available) }} available, {{ $item->classCount($class->id, Availability::Maybe) }} maybe</span>@endforeach</p>
        @if($event->confirmed_slot_id === $item->slot->id)
            <p><b>This date is confirmed.</b></p>
        @elseif(! $event->isCancelled() && ! $item->slot->hasStarted())
            <form method="post" action="{{ route('team.manage.confirm', $event) }}" data-confirm="Confirm this date?{{ $event->isOpen() ? ' This also closes the poll.' : '' }}">@csrf<input type="hidden" name="slot_id" value="{{ $item->slot->id }}"><button class="button ghost" type="submit">Confirm this date</button></form>
        @endif
        <div class="team-columns">
            @foreach(Availability::cases() as $status)
                <div>
                    <h3>{{ $status->emoji() }} {{ $status->label() }} ({{ $item->count($status) }})</h3>
                    <ul>@forelse($item->with($status) as $response)<li>{{ $response->discord_name }}@if($response->classes->isNotEmpty()) <small>{{ $response->classes->pluck('name')->implode(', ') }}</small>@endif</li>@empty<li class="team-muted">None</li>@endforelse</ul>
                </div>
            @endforeach
            <div>
                <h3>No answer @if($item->missing !== null)({{ $item->missing->count() }})@endif</h3>
                <ul>@if($item->missing === null)<li class="team-muted">Team list unavailable</li>@else @forelse($item->missing as $driver)<li>{{ $driver->name }}</li>@empty<li class="team-muted">Everyone has answered</li>@endforelse @endif</ul>
            </div>
        </div>
    </section>
@endforeach
