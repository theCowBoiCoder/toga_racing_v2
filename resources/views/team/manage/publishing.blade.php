@php $state = $event->publish_state; @endphp
@if($event->isDraft())
    @if($state === \App\Enums\PublishState::Uncertain)
        <section class="team-card team-warning">
            <h2>Check Discord before continuing</h2>
            <p>We lost contact with Discord while posting this event, so the poll may already be in the channel. {{ $event->publish_error }}</p>
            <form method="post" action="{{ route('team.manage.publish.posted', $event) }}" class="enquiry-form team-inline">@csrf<label>It was posted: paste the message link<input name="message" required></label><button class="button" type="submit">Link this message</button></form>
            <form method="post" action="{{ route('team.manage.publish.not-posted', $event) }}" data-confirm="Have you checked the channel? Publishing again when the poll is already there will post it twice.">@csrf<button class="button ghost" type="submit">It was not posted</button></form>
        </section>
    @elseif($state?->isInFlight())
        <section class="team-card"><h2>Publishing to Discord</h2><p>This usually takes a few seconds. Refresh the page to see the result.</p></section>
    @else
        <section class="team-card">
            <h2>Publish this poll</h2>
            @if($state === \App\Enums\PublishState::Failed)<p class="team-error"><b>The last attempt did not post:</b> {{ $event->publish_error }}</p>@endif
            @if(config('team_events.publishing_enabled'))
                <p>This posts the preview below to Discord, mentions the drivers who can respond and opens voting.</p>
                <form method="post" action="{{ route('team.manage.publish', $event) }}" data-confirm="Post this poll to Discord and notify drivers?">@csrf<button class="button" type="submit">Publish to Discord →</button></form>
            @else
                <p>Publishing is switched off for this site, so drafts can be prepared but not posted.</p>
            @endif
        </section>
    @endif
@endif
