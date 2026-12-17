@extends('team.layout')
@section('title', $event->name)
@section('heading'){{ $event->name }}@endsection
@section('intro')<p>{{ $event->simulator }} · {{ $event->raceTypeLabel() }} · {{ $event->track }}@if($event->duration_minutes) · {{ \App\Services\TeamEvents\PollMessage::duration($event->duration_minutes) }}@endif</p>@endsection
@section('content')
    @php $open = $canRespond && $event->acceptsResponses(); @endphp
    <div class="team-actions">
        <a class="button ghost" href="{{ route('team.events') }}">All events</a>
        @if($teamMember->isManager())<a class="button ghost" href="{{ route('team.manage.show', $event) }}">Manage this event</a>@endif
    </div>
    @if($event->isCancelled())
        <p class="team-notice">This event has been cancelled.</p>
    @elseif(! $canRespond)
        <p class="team-notice">You can see this event as a manager. Responding needs a driver role that matches its audience.</p>
    @elseif(! $open)
        <p class="team-notice">Responses are closed. Your saved answers are below.</p>
    @elseif($event->response_deadline_at)
        <p class="team-notice">Respond by @include('team.time', ['at' => $event->response_deadline_at])</p>
    @endif

    @if($selection) @include('team.selection') @endif

    <form method="post" action="{{ route('team.events.respond', $event) }}">
        @csrf
        <input type="hidden" name="poll_version" value="{{ $event->poll_version }}">
        @foreach($event->slots as $slot)
            @php
                $answer = $answers->get($slot->id);
                $chosen = old("answers.{$slot->id}.status", $answer?->status->value);
                $classes = old('answers') !== null ? (array) old("answers.{$slot->id}.classes", []) : ($answer?->classes->modelKeys() ?? []);
                $locked = ! $open || $slot->hasStarted();
            @endphp
            <fieldset class="team-card team-answer" @disabled($locked)>
                <legend>@include('team.time', ['at' => $slot->starts_at])</legend>
                @unless($answer)<p>You have not answered this date yet.</p>@endunless
                <p id="answer-{{ $slot->id }}"><b>1.</b> Can you race?</p>
                <div class="team-choices" role="group" aria-labelledby="answer-{{ $slot->id }}">
                    @foreach(\App\Enums\Availability::cases() as $status)
                        <label class="team-choice"><input type="radio" name="answers[{{ $slot->id }}][status]" value="{{ $status->value }}" @checked($chosen === $status->value)><span>{{ $status->label() }}</span></label>
                    @endforeach
                </div>
                <p id="classes-{{ $slot->id }}"><b>2.</b> If so, pick every class you can drive</p>
                <div class="team-choices" role="group" aria-labelledby="classes-{{ $slot->id }}">
                    @foreach($event->classes as $class)
                        <label class="team-choice"><input type="checkbox" name="answers[{{ $slot->id }}][classes][]" value="{{ $class->id }}" @checked(in_array($class->id, array_map(intval(...), $classes), true))><span>{{ $class->name }}</span></label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
        @if($open)<button class="button" type="submit">Save my availability</button>@endif
    </form>

    <section class="team-card team-who" aria-labelledby="who-heading">
        <h2 id="who-heading">Who can race</h2>
        <p>Every driver who can open this event sees these answers. Being available does not mean a driver has been chosen.</p>
        @foreach($summary->slots as $item)
            <h3>@include('team.time', ['at' => $item->slot->starts_at])@if($event->confirmed_slot_id === $item->slot->id) <span class="team-badge team-badge-open">Confirmed</span>@endif</h3>
            <div class="team-columns">
                @foreach(\App\Enums\Availability::cases() as $status)
                    <div>
                        <h4>{{ $status->emoji() }} {{ $status->label() }} ({{ $item->count($status) }})</h4>
                        <ul>@forelse($item->with($status) as $response)<li>{{ $response->discord_name }}@if($response->classes->isNotEmpty()) <small>{{ $response->classes->pluck('name')->implode(', ') }}</small>@endif</li>@empty<li class="team-muted">None</li>@endforelse</ul>
                    </div>
                @endforeach
            </div>
        @endforeach
    </section>
@endsection
