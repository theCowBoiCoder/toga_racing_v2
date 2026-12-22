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
    // Said they can race, and not already in a place.
    $free = $answers->filter(fn ($answer, $id) => $answer->status === Availability::Available && ! $selections->get($id)?->isActive())
        ->sortBy(fn ($answer) => mb_strtolower($answer->discord_name));
    $inTeams = $event->selections->filter->isActive()->groupBy('race_event_entry_id');
    $channelsOn = \App\Services\TeamEvents\TeamChannels::isEnabled();
@endphp
<section class="team-card" id="line-up" aria-labelledby="line-up-heading">
    <h2 id="line-up-heading">Line-up for {{ $event->formatLocal($slot->starts_at) }}</h2>
    <p>Only managers and the drivers in the line-up can see it. Drivers are told privately when their place changes.</p>

    <h3>Teams</h3>
    <ul class="team-log">
        @forelse($event->entries as $entry)
            <li class="team-entry"><span><b>{{ $entry->title() }}</b> {{ $entry->raceClass->name }}@if($entry->car), {{ $entry->car }}@endif
                <small class="team-names">@forelse($inTeams->get($entry->id, []) as $selection)<span>{{ $selection->discord_name }}{{ $selection->role === 'reserve' ? ' (reserve)' : '' }}: {{ $selection->acknowledged_at ? 'confirmed' : 'waiting to confirm' }}</span>@empty<span>No drivers yet</span>@endforelse</small>
                @if($entry->channel_error)<small class="team-error">Discord channel: {{ $entry->channel_error }}</small>@elseif($entry->channel_requested_at && ! $entry->channel_id)<small>The Discord channel is being created.</small>@endif</span>
                @if($entry->channel_id)<a class="team-link" href="https://discord.com/channels/{{ config('team_events.guild_id') }}/{{ $entry->channel_id }}">Open channel <span class="team-hidden">for {{ $entry->title() }}</span></a>@endif
                @if($channelsOn && $editable && (! $entry->channel_requested_at || $entry->channel_error))<form method="post" action="{{ route('team.manage.entries.channel', [$event, $entry->id]) }}">@csrf<button class="team-link" type="submit">{{ $entry->channel_requested_at ? 'Try channel again' : 'Create channel' }} <span class="team-hidden">for {{ $entry->title() }}</span></button></form>@endif
                @if($entry->stint_plan_id)<a class="team-link" href="{{ route('team.manage.stint-plan', [$event, $entry->id]) }}">Open stint plan</a>@elseif(! $stintObstacle)<form method="post" action="{{ route('team.manage.stint-plan', [$event, $entry->id]) }}">@csrf<button class="team-link" type="submit">Start stint plan</button></form>@endif
                @if($editable)<form method="post" action="{{ route('team.manage.entries.destroy', [$event, $entry->id]) }}">@csrf @method('delete')<button class="team-link" type="submit">Remove <span class="team-hidden">{{ $entry->title() }}</span></button></form>@endif</li>
        @empty
            <li class="team-muted">No teams yet. Create one from the drivers who can race.</li>
        @endforelse
    </ul>
    @if($editable)
        <h3>Create a team</h3>
        <form method="post" action="{{ route('team.manage.entries.store', $event) }}" class="enquiry-form team-form">
            @csrf
            <input type="hidden" name="line_up_version" value="{{ $event->line_up_version }}">
            <div class="field-grid">
                <label>Team name<input name="entry_name" value="{{ old('entry_name', 'Car '.($event->entries->count() + 1)) }}" maxlength="80" required></label>
                <label>Team number<input name="entry_number" value="{{ old('entry_number') }}" inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3" title="1 to 3 digits" required></label>
                <label>Class<select name="entry_class_id" required>@foreach($event->classes as $class)<option value="{{ $class->id }}" @selected(old('entry_class_id') == $class->id)>{{ $class->name }}</option>@endforeach</select></label>
                <label>Car<input name="entry_car" value="{{ old('entry_car') }}" list="known-cars" maxlength="120" required></label>
                <datalist id="known-cars">@foreach($knownCars as $car)<option value="{{ $car }}"></option>@endforeach</datalist>
            </div>
            <p id="free-drivers"><b>Tick the drivers for this team</b> Only those who said they can race are listed.</p>
            <div class="team-choices team-ticks" role="group" aria-labelledby="free-drivers">
                @forelse($free as $id => $answer)
                    <label class="team-choice"><input type="checkbox" name="entry_drivers[]" value="{{ $id }}" @checked(in_array((string) $id, (array) old('entry_drivers', []), true))><span>{{ $answer->discord_name }}@if($answer->classes->isNotEmpty()) · {{ $answer->classes->pluck('name')->implode(', ') }}@endif{{ $selections->get($id)?->withdrawn_at ? ' · withdrew earlier' : '' }}</span></label>
                @empty
                    <p>Nobody else has said they can race on this date. You can still add drivers below, with a reason.</p>
                @endforelse
            </div>
            @if($channelsOn)
                <p id="team-channel"><b>Discord</b></p>
                <div class="team-choices team-ticks" role="group" aria-labelledby="team-channel">
                    <label class="team-choice"><input type="checkbox" name="entry_channel" value="1" @checked(! session()->hasOldInput('entry_name') || old('entry_channel'))><span>Create a private {{ $event->simulator }} channel for this team</span></label>
                </div>
            @endif
            <div class="team-actions"><button class="button" type="submit">Create team</button></div>
        </form>
    @endif

    @if($stintObstacle && $event->entries->isNotEmpty())<p>{{ $stintObstacle }}</p>@endif

    <h3>All drivers</h3>
    <p>Move drivers between teams, choose reserves, or add someone who did not say they are available.</p>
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
