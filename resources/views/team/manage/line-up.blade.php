@php
    use App\Enums\Availability;
    $slot = $event->confirmedSlot;
    $item = $summary->slots->get($slot->id);
    $answers = $item->responses->keyBy('discord_user_id');
    $selections = $event->selections->keyBy('discord_user_id');
    $order = ['available' => 0, 'maybe' => 1, '' => 2, 'unavailable' => 3];
    // Everyone eligible, plus anyone already chosen or who answered, so nobody disappears if their role changes.
    $people = $answers->map->discord_name->union($selections->map->discord_name)->union($names)
        ->sortBy(fn ($name, $id) => [$order[$answers->get($id)?->status->value ?? ''], mb_strtolower($name)]);
    $editable = ! $event->isCancelled() && ! $slot->hasStarted();
@endphp
<section class="team-card" id="line-up" aria-labelledby="line-up-heading">
    <h2 id="line-up-heading">Line-up for {{ $event->formatLocal($slot->starts_at) }}</h2>
    <p>Only managers and the drivers in the line-up can see it. Drivers are told privately when their place changes.</p>

    <h3>Cars</h3>
    <ul class="team-log">
        @forelse($event->entries as $entry)
            <li class="team-entry"><span><b>{{ $entry->name }}</b> {{ $entry->raceClass->name }}@if($entry->car), {{ $entry->car }}@endif</span>
                @if($entry->stint_plan_id)<a class="team-link" href="{{ route('team.manage.stint-plan', [$event, $entry->id]) }}">Open stint plan</a>@elseif(! $stintObstacle)<form method="post" action="{{ route('team.manage.stint-plan', [$event, $entry->id]) }}">@csrf<button class="team-link" type="submit">Start stint plan</button></form>@endif
                @if($editable)<form method="post" action="{{ route('team.manage.entries.destroy', [$event, $entry->id]) }}">@csrf @method('delete')<button class="team-link" type="submit">Remove <span class="team-hidden">{{ $entry->name }}</span></button></form>@endif</li>
        @empty
            <li class="team-muted">No cars yet. Add one before choosing drivers.</li>
        @endforelse
    </ul>
    @if($editable)
        <form method="post" action="{{ route('team.manage.entries.store', $event) }}" class="enquiry-form team-inline">
            @csrf
            <label>Name<input name="entry_name" value="{{ old('entry_name', 'Car '.($event->entries->count() + 1)) }}" maxlength="80" required></label>
            <label>Class<select name="entry_class_id" required>@foreach($event->classes as $class)<option value="{{ $class->id }}" @selected(old('entry_class_id') == $class->id)>{{ $class->name }}</option>@endforeach</select></label>
            <label>Car model <small>Optional</small><input name="entry_car" value="{{ old('entry_car') }}" maxlength="120"></label>
            <button class="button ghost" type="submit">Add car</button>
        </form>
    @endif

    @if($stintObstacle && $event->entries->isNotEmpty())<p>{{ $stintObstacle }}</p>@endif

    <h3>Drivers</h3>
    <form method="post" action="{{ route('team.manage.line-up', $event) }}" class="enquiry-form">
        @csrf @method('put')
        <input type="hidden" name="line_up_version" value="{{ $event->line_up_version }}">
        <fieldset class="team-line-up" @disabled(! $editable)>
            <legend class="team-hidden">Choose a place for each driver</legend>
            @forelse($people as $id => $name)
                @php
                    $answer = $answers->get($id);
                    $selection = $selections->get($id);
                    $place = old("drivers.{$id}.place", $selection?->place() ?? '');
                @endphp
                <div class="team-person">
                    <div><b>{{ $name }}</b><small>{{ $answer ? $answer->status->label() : 'No answer' }}@if($answer?->classes->isNotEmpty()) · {{ $answer->classes->pluck('name')->implode(', ') }}@endif</small>
                        @if($selection)<small>{{ $selection->describe() }}@if($selection->isActive()) · {{ $selection->acknowledged_at ? 'confirmed by driver' : 'waiting for driver to confirm' }}@endif</small>@endif</div>
                    <label>Place<select name="drivers[{{ $id }}][place]">
                        <option value="">Not selected</option>
                        @foreach($event->entries as $entry)<option value="driver:{{ $entry->id }}" @selected($place === "driver:{$entry->id}")>Drive {{ $entry->name }}</option><option value="reserve:{{ $entry->id }}" @selected($place === "reserve:{$entry->id}")>Reserve for {{ $entry->name }}</option>@endforeach
                        <option value="reserve" @selected($place === 'reserve')>Reserve for any car</option>
                    </select></label>
                    @if($answer?->status !== Availability::Available)<label>Reason to select anyway<input name="drivers[{{ $id }}][reason]" value="{{ old("drivers.{$id}.reason", $selection?->override_reason) }}" maxlength="300"></label>@endif
                </div>
            @empty
                <p>No drivers to show. The team list may be unavailable.</p>
            @endforelse
            @if($editable && $people->isNotEmpty())<button class="button" type="submit">Save line-up</button>@endif
        </fieldset>
    </form>

    @if(\App\Services\TeamEvents\EventThreads::isEnabled() && ! $event->isCancelled())
        <h3>Discord discussion thread</h3>
        @if($event->thread_error)<p class="team-error"><b>The last update failed:</b> {{ $event->thread_error }}</p>@endif
        @if($event->thread_archived_at)
            <p>The thread has been archived.</p>
        @elseif($event->thread_id && ! $event->thread_error)
            <p>A private thread is open for the line-up. People are added and removed as it changes.</p>
        @elseif($event->thread_requested_at && ! $event->thread_error)
            <p>The thread is being created.</p>
        @else
            <p>Creates a private discussion thread and adds everyone in the line-up.</p>
            <form method="post" action="{{ route('team.manage.thread', $event) }}">@csrf<button class="button ghost" type="submit">{{ $event->thread_requested_at ? 'Try again' : 'Create thread' }}</button></form>
        @endif
    @endif
</section>
