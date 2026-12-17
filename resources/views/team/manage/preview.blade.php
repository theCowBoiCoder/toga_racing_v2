{{-- The same embed Discord receives, with its timestamps shown in the event's timezone. --}}
@php
    $render = function (string $text) use ($event) {
        $text = preg_replace('/ · <t:\d+:R>/', '', $text);
        $text = preg_replace_callback('/<t:(\d+):F>/', fn ($match) => $event->formatLocal(\Carbon\CarbonImmutable::createFromTimestamp($match[1], 'UTC')), $text);

        return preg_replace('/\\\\([\\\\*_~`|>\[\]#])/', '$1', $text);
    };
@endphp
<section class="team-card" aria-labelledby="preview-heading">
    <h2 id="preview-heading">Discord preview</h2>
    <div class="team-embed">
        <strong>{{ $render($embed['title']) }}</strong>
        <p>{{ $render($embed['description']) }}</p>
        <dl>@foreach($embed['fields'] as $field)<div><dt>{{ $field['name'] }}</dt><dd>{!! nl2br(e($render($field['value']))) !!}</dd></div>@endforeach</dl>
        <small>{{ $embed['footer']['text'] }}</small>
    </div>
    <p>Posts to <b>{{ collect(config('team_events.channels'))->firstWhere('id', $event->discord_channel_id)['label'] ?? 'an unknown channel' }}</b> for <b>{{ collect(config('team_events.driver_roles'))->firstWhere('id', $event->audience_role_id)['label'] ?? 'all drivers' }}</b>.</p>
</section>
