@extends('team.layout')
@section('title', $event->name)
@section('kicker', 'TEAM MANAGEMENT')
@section('heading'){{ $event->name }}@endsection
@section('intro')<p><span class="team-badge team-badge-{{ $event->status->value }}">{{ $event->status->label() }}</span> Created by {{ $event->created_by_discord_name }}. Times below are {{ $event->timezone }}.</p>@endsection
@section('content')
    <div class="team-actions">
        @if($event->isEditable() || $event->acceptsResponses())<a class="button ghost" href="{{ route('team.manage.edit', $event) }}">{{ $event->isDraft() ? 'Edit draft' : 'Edit event' }}</a>@endif
        @if($event->acceptsResponses())<form method="post" action="{{ route('team.manage.remind', $event) }}" data-confirm="Send a private reminder to each driver who still has a date to answer?">@csrf<button class="button" type="submit">Remind drivers</button></form>@endif
        @if($event->isOpen())<form method="post" action="{{ route('team.manage.close', $event) }}" data-confirm="Close this poll? Drivers will not be able to respond or change their answers.">@csrf<button class="button ghost" type="submit">Close poll</button></form>@endif
        <form method="post" action="{{ route('team.manage.duplicate', $event) }}">@csrf<button class="button ghost" type="submit">Duplicate</button></form>
        @if(!$event->isCancelled())<form method="post" action="{{ route('team.manage.cancel', $event) }}" data-confirm="Cancel this event? Drivers who said they could race will be told.">@csrf<button class="button ghost" type="submit">Cancel event</button></form>@endif
        <a class="button ghost" href="{{ route('team.manage.index') }}">All events</a>
    </div>
    @include('team.manage.publishing')
    @if($event->sync_error)<section class="team-card team-warning"><h2>Discord is out of date</h2><p>The poll message could not be updated. {{ $event->sync_error }}</p><form method="post" action="{{ route('team.manage.sync', $event) }}">@csrf<button class="button" type="submit">Try again</button></form></section>@endif
    @if($attendance?->isNotEmpty()) @include('team.manage.attendance') @endif
    @if($event->confirmedSlot) @include('team.manage.line-up') @endif
    @if($summary) @include('team.manage.summary') @endif
    @if($event->isDraft()) @include('team.manage.preview') @endif
    @include('team.manage.history')
@endsection
