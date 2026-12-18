<div class="cm-session" data-session-row>
    <span class="cm-session-label" aria-hidden="true"></span>
    <input type="time" class="form-control" name="weekly_timings[{{ $day }}][{{ $index }}][start]" value="{{ $session['start'] ?? '' }}" aria-label="Opens at" @disabled($disabled ?? false)>
    <span class="cm-session-sep">to</span>
    <input type="time" class="form-control" name="weekly_timings[{{ $day }}][{{ $index }}][end]" value="{{ $session['end'] ?? '' }}" aria-label="Closes at" @disabled($disabled ?? false)>
    <button type="button" class="cm-icon-btn is-danger" data-remove-session title="Remove session" aria-label="Remove session">
        <i class="bi bi-x-lg"></i>
    </button>
</div>
