{{-- Goes straight to events when signed in, otherwise to the Discord sign-in. --}}
@if(app(\App\Services\TeamEvents\TeamAccess::class)->isConfigured())<a href="{{ route('team.events') }}" rel="nofollow">Team login</a>@endif
