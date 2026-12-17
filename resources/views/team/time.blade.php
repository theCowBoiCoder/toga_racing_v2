{{-- Shown in the event's timezone, then replaced with the reader's own by team-events.js. --}}
<time datetime="{{ $at->toIso8601ZuluString() }}" data-local-time>{{ $event->formatLocal($at) }}</time>
