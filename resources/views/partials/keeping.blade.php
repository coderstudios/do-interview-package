{{-- How long this interview is kept, with the controls to save it and to delete it now.
     $keeping comes from Retention\Keeping. The controls need no JavaScript. --}}
<section class="card" id="keeping">
  <h2>How long we keep this</h2>
  @if ($keeping['until'] === null)
    <p>This interview is deleted soon after you finish.</p>
  @elseif ($keeping['until']->isPast())
    <p>This interview is due to be deleted, and will go in the next few minutes.</p>
  @else
    <p>This interview will be deleted on <b id="kept-until">{{ $keeping['until']->format('j F Y') }} at {{ $keeping['until']->format('H:i') }}</b>: what you typed and pasted, the questions, the transcript and the feedback.</p>
  @endif
  @if ($keeping['savedUrl'] !== null)
    <p class="note">{{ $keeping['saved']
      ? 'You asked us to save it, so it is kept for '.$keeping['days'].' days after your last session.'
      : 'It is not saved, so it is kept for '.$keeping['hours'].' hours after your last session. Saving it keeps it for '.$keeping['days'].' days.' }}</p>
    <form method="post" action="{{ $keeping['savedUrl'] }}" class="inline" id="saved-form">
      @csrf
      <input type="hidden" name="saved" value="{{ $keeping['saved'] ? '0' : '1' }}">
      @if ($keeping['from'] !== null)<input type="hidden" name="from" value="{{ $keeping['from'] }}">@endif
      <button type="submit" class="quiet">{{ $keeping['saved'] ? 'Stop saving this interview' : 'Save this interview' }}</button>
    </form>
    <details class="delete">
      <summary>Delete this interview now</summary>
      <p>This deletes what you typed and pasted, the questions, the transcript and the feedback, straight away. It can't be undone.</p>
      <form method="post" action="{{ $keeping['deleteUrl'] }}" class="inline" id="delete-form">
        @csrf
        @method('DELETE')
        @if ($keeping['from'] !== null)<input type="hidden" name="from" value="{{ $keeping['from'] }}">@endif
        <button type="submit" class="danger">Delete it now</button>
      </form>
    </details>
  @endif
</section>
