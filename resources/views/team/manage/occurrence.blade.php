{{-- Only asked when the entered time happens twice because the clocks go back. --}}
@if(\App\Services\TeamEvents\LocalTime::isAmbiguous(is_string($time) ? $time : '', is_string($timezone) ? $timezone : ''))
    <label>The clocks go back that night. Which one?<select name="{{ $name }}"><option value="">Choose</option><option value="first" @selected($selected === 'first')>First, before the clocks change</option><option value="second" @selected($selected === 'second')>Second, after the clocks change</option></select></label>
@endif
