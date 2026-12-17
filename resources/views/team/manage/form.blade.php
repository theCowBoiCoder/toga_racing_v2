@extends('team.layout')
@section('title', $event->exists ? 'Edit event' : 'New event')
@section('kicker', 'TEAM MANAGEMENT')
@section('heading'){{ $event->exists ? 'EDIT' : 'NEW' }} <em>EVENT.</em>@endsection
@section('content')
    @php
        $value = fn (string $key) => old($key, $input[$key] ?? null);
        $timezone = $value('timezone');
        $slots = collect((array) old('slots', $input['slots']))->filter(fn ($slot) => is_array($slot))->values();
        $setBySimulator = collect(config('team_events.simulators'))->mapWithKeys(fn ($simulator) => [$simulator => (object) \App\Services\TeamEvents\RaceEventData::setBySimulator($simulator)]);
        $localInput = fn ($time) => str_replace(' ', 'T', (string) $time);
    @endphp
    @if($event->isOpen())<p class="team-notice">This poll is live. Changing a date, class, simulator, track or race length sets aside the answers it affects, and those drivers are asked to respond again. Other answers are kept. The channel and audience are fixed.</p>@endif
    <form method="post" action="{{ $event->exists ? route('team.manage.update', $event) : route('team.manage.store') }}" class="enquiry-form team-form">
        @csrf
        @if($event->exists) @method('put') @endif

        <div class="field-grid">
            <label>Event name<input name="name" value="{{ $value('name') }}" maxlength="180" required placeholder="e.g. 6 Hours of Spa"></label>
            <label>Track<input name="track" value="{{ $value('track') }}" maxlength="160" required></label>
            <label>Simulator<select name="simulator" required data-sets="{{ json_encode($setBySimulator) }}"><option value="">Choose a simulator</option>@foreach(config('team_events.simulators') as $simulator)<option @selected($value('simulator') === $simulator)>{{ $simulator }}</option>@endforeach</select></label>
            <label>Race type<select name="race_type" required><option value="">Choose a race type</option>@foreach(config('team_events.race_types') as $key => $label)<option value="{{ $key }}" @selected($value('race_type') === $key)>{{ $label }}</option>@endforeach</select></label>
            <label>Race length in minutes <small>Optional</small><input type="number" name="duration_minutes" min="1" max="10080" value="{{ $value('duration_minutes') }}"></label>
            <label>Drivers needed <small>Optional</small><input type="number" name="required_drivers" min="1" max="100" value="{{ $value('required_drivers') }}"></label>
        </div>
        <label>Car classes <small>Separate with commas · up to {{ config('team_events.max_classes') }}</small><input name="class_list" value="{{ old('class_list', implode(', ', $input['classes'])) }}" required placeholder="GT3, LMP2"></label>

        <fieldset class="team-slots">
            <legend>Dates and times</legend>
            <label>Timezone for every time below<select name="timezone" required>@foreach($timezones as $zone)<option @selected($timezone === $zone)>{{ $zone }}</option>@endforeach</select></label>
            <div data-slots data-max="{{ config('team_events.max_slots') }}">
                @foreach($slots as $index => $slot)
                    <div class="team-slot" data-slot>
                        <label><span>Option <span data-slot-number>{{ $index + 1 }}</span></span><input type="datetime-local" name="slots[{{ $index }}][at]" value="{{ $localInput($slot['at'] ?? '') }}"></label>
                        @include('team.manage.occurrence', ['name' => "slots[{$index}][occurrence]", 'time' => $slot['at'] ?? '', 'selected' => $slot['occurrence'] ?? null])
                        <button type="button" class="team-link" data-remove-slot>Remove</button>
                    </div>
                @endforeach
            </div>
            <button type="button" class="button ghost" data-add-slot>Add another option</button>
        </fieldset>

        <div class="field-grid">
            <div>
                <label>Respond by <small>Optional</small><input type="datetime-local" name="response_deadline" value="{{ $localInput($value('response_deadline')) }}"></label>
                @include('team.manage.occurrence', ['name' => 'response_deadline_occurrence', 'time' => $value('response_deadline'), 'selected' => $value('response_deadline_occurrence')])
            </div>
            <label>Discord channel <small data-set-note="discord_channel_id" hidden>Set by the simulator</small><select name="discord_channel_id" required><option value="">Choose a channel</option>@foreach(config('team_events.channels') as $channel)<option value="{{ $channel['id'] }}" @selected($value('discord_channel_id') === $channel['id'])>{{ $channel['label'] }}</option>@endforeach</select></label>
            <label>Who can respond <small data-set-note="audience_role_id" hidden>Set by the simulator</small><select name="audience_role_id"><option value="">All drivers</option>@foreach(config('team_events.driver_roles') as $role)<option value="{{ $role['id'] }}" @selected($value('audience_role_id') === $role['id'])>{{ $role['label'] }} only</option>@endforeach</select></label>
        </div>

        <div class="team-actions">
            <button class="button" type="submit">{{ $event->exists && ! $event->isDraft() ? 'Save changes' : 'Save draft' }}</button>
            <a class="button ghost" href="{{ $event->exists ? route('team.manage.show', $event) : route('team.manage.index') }}">Back</a>
        </div>
    </form>
@endsection
