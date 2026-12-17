{{-- Shown only to drivers in the line-up. --}}
<section class="team-card" aria-labelledby="place-heading">
    <h2 id="place-heading">You are in the line-up</h2>
    <p><b>{{ $selection->describe() }}</b><br>@include('team.time', ['at' => $event->confirmedSlot->starts_at])</p>
    @if(! $event->isCancelled() && ! $event->confirmedSlot->hasStarted())
        <div class="team-actions">
            @if($selection->acknowledged_at)
                <p>You have confirmed your place.</p>
            @else
                <form method="post" action="{{ route('team.events.place', $event) }}">@csrf<input type="hidden" name="answer" value="accept"><button class="button" type="submit">Confirm my place</button></form>
            @endif
            <form method="post" action="{{ route('team.events.place', $event) }}" data-confirm="Give up your place? The event manager will be told.">@csrf<input type="hidden" name="answer" value="withdraw"><button class="button ghost" type="submit">Withdraw</button></form>
        </div>
    @endif
    <h3>Full line-up</h3>
    <ul class="team-log">@foreach($lineUp as $place)<li><b>{{ $place->discord_name }}</b> {{ $place->describe() }}</li>@endforeach</ul>
</section>
