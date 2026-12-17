<section class="team-card" aria-labelledby="history-heading">
    <h2 id="history-heading">Event log</h2>
    <ul class="team-log">
        @foreach($event->audits as $entry)
            <li><b>{{ str($entry->action)->replace('_', ' ')->ucfirst() }}</b> by {{ $entry->actor_name }} <small>{{ $event->formatLocal($entry->created_at) }}</small>
                @if($entry->details)<br><small>{{ collect($entry->details)->map(fn ($value, $key) => str($key)->replace('_', ' ').': '.(is_array($value) ? str(implode(', ', $value))->replace('_', ' ') : $value))->implode(' · ') }}</small>@endif</li>
        @endforeach
    </ul>
    @if($undelivered->isNotEmpty())
        <h3>Messages that did not arrive</h3>
        <ul class="team-log">@foreach($undelivered as $notice)<li>{{ $names[$notice->discord_user_id] ?? 'Discord user '.$notice->discord_user_id }}: {{ $notice->kind }} <small>{{ $notice->error }}</small></li>@endforeach</ul>
    @endif
</section>
