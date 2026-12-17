@extends('team.layout')
@section('title', $event->name)
@section('kicker', 'TEAM MANAGEMENT')
@section('heading'){{ $event->name }}@endsection
@section('intro')<p><span class="team-badge team-badge-{{ $event->status->value }}">{{ $event->status->label() }}</span> Created by {{ $event->created_by_discord_name }}. Times below are {{ $event->timezone }}.</p>@endsection
@section('content')
    <div class="team-actions">
        @if($event->isEditable())<a class="button ghost" href="{{ route('team.manage.edit', $event) }}">Edit draft</a>@endif
        <a class="button ghost" href="{{ route('team.manage.index') }}">All events</a>
    </div>
    @include('team.manage.publishing')
    @if($event->sync_error)<section class="team-card team-warning"><h2>Discord is out of date</h2><p>The poll message could not be updated. {{ $event->sync_error }}</p></section>@endif
    @if($summary) @include('team.manage.summary') @endif
    @if($event->isDraft()) @include('team.manage.preview') @endif
@endsection
