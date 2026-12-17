<section class="team-card" aria-labelledby="attendance-heading">
    <h2 id="attendance-heading">Who raced</h2>
    <p>Record what actually happened. Nothing is assumed from availability or selection.</p>
    <form method="post" action="{{ route('team.manage.attendance', $event) }}" class="enquiry-form">
        @csrf @method('put')
        @foreach($attendance as $row)
            <div class="team-person">
                <div><b>{{ $row['driver'] }}</b><small>{{ $row['selection'] }}</small></div>
                <label>Attendance<select name="attendance[{{ $row['id'] }}]"><option value="">Not recorded</option><option value="yes" @selected($row['attendance'] === 'Raced')>Raced</option><option value="no" @selected($row['attendance'] === 'Did not race')>Did not race</option></select></label>
            </div>
        @endforeach
        <button class="button" type="submit">Save attendance</button>
    </form>
</section>
