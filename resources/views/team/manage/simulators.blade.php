@extends('team.layout')
@section('title', 'Simulators')
@section('kicker', 'TEAM MANAGEMENT')
@section('heading')TEAM <em>SIMULATORS.</em>@endsection
@section('intro')<p>Give a simulator its own driver role and poll channel, and every new event for it uses them. Leave either empty to choose it on each event.</p>@endsection
@section('content')
    <div class="team-actions"><a class="button ghost" href="{{ route('team.manage.index') }}">Back to events</a></div>
    @unless($areSaved)<p class="team-notice">These settings come from the server configuration. The first time you save, they are all copied here and this page takes over.</p>@endunless
    @if($roles === null || $channels === null)<p class="team-notice team-warning" role="status">Discord did not supply its {{ collect(['roles' => $roles, 'channels' => $channels])->filter(fn ($list) => $list === null)->keys()->implode(' or ') }}, so those cannot be changed right now. Names and on/off still can. Reload the page to try again.</p>@endif
    @if($commandOutdated)
        <section class="team-card team-warning" aria-labelledby="command-heading">
            <h2 id="command-heading">Discord menus are being updated</h2>
            <p>The choices in <b>/race-event</b> do not match this page yet. If this message is still here after a few minutes, try again.</p>
            <form method="post" action="{{ route('team.manage.simulators.command') }}">@csrf<button class="button ghost" type="submit">Try again</button></form>
        </section>
    @endif

    @foreach([...$simulators, new \App\Models\RaceEventSimulator] as $simulator)
        @php
            $isNew = $simulator->name === null;
            $resubmitted = session()->hasOldInput() && (string) old('current') === (string) $simulator->name;
            $value = fn (string $key) => $resubmitted ? old($key, $simulator->$key) : $simulator->$key;
        @endphp
        <section class="team-card" aria-labelledby="simulator-{{ $loop->index }}">
            @unless($isNew)<span class="team-badge {{ $simulator->is_active ? 'team-badge-open' : '' }}">{{ $simulator->is_active ? 'On' : 'Off' }}</span>@endunless
            <h2 id="simulator-{{ $loop->index }}">{{ $simulator->name ?? 'Add a simulator' }}</h2>
            <form method="post" action="{{ route('team.manage.simulators.save') }}" class="enquiry-form team-form">
                @csrf @method('put')
                <input type="hidden" name="current" value="{{ $simulator->name }}">
                <div class="field-grid">
                    <label>Name<input name="name" value="{{ $value('name') }}" maxlength="40" required></label>
                    <label>Status<select name="is_active"><option value="1" @selected($value('is_active'))>On</option><option value="0" @selected(! $value('is_active'))>Off: not offered for new events</option></select></label>
                    @foreach([['driver_role_id', 'Driver role', $roles, 'Choose on each event'], ['discord_channel_id', 'Poll channel', $channels, 'Choose on each event']] as [$field, $label, $options, $none])
                        <label>{{ $label }}<select name="{{ $field }}" @disabled($options === null)>
                            <option value="">{{ $none }}</option>
                            @if($simulator->$field && ! isset($options[$simulator->$field]))<option value="{{ $simulator->$field }}" @selected($value($field) === $simulator->$field)>{{ $options === null ? 'Unchanged' : 'Not found in Discord' }} ({{ $simulator->$field }})</option>@endif
                            @foreach($options ?? [] as $id => $name)<option value="{{ $id }}" @selected($value($field) === (string) $id)>{{ $name }}</option>@endforeach
                        </select></label>
                    @endforeach
                </div>
                @if($simulator->updated_by_name)<p class="team-muted">Last changed by {{ $simulator->updated_by_name }} on {{ $simulator->updated_at->timezone(config('team_events.default_timezone'))->format('j M Y, H:i') }}</p>@endif
                <div class="team-actions"><button class="button" type="submit">{{ $isNew ? 'Add simulator' : 'Save' }}</button></div>
            </form>
        </section>
    @endforeach

    <section class="team-card" aria-labelledby="effects-heading">
        <h2 id="effects-heading">What changes affect</h2>
        <ul class="team-advice">
            <li>Turning a simulator off only stops new events being created for it. Its existing events, answers and history stay as they are.</li>
            <li>Published polls stay in the channel, and with the drivers, they were posted to. A draft uses the new settings the next time it is saved.</li>
            <li>Renaming also renames the simulator on existing events. For a different simulator, add a new one and turn the old one off.</li>
            <li>Anyone with a simulator's driver role can see team events.</li>
        </ul>
    </section>
@endsection
