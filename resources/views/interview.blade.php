@extends('do-interview::layout')

@section('title', 'Your practice interview')

@section('content')
<main data-state="{{ $state }}">
  <header>
    <h1>Your practice interview</h1>
    @if ($state !== 'deleted')<p class="sub">{{ $interview->role }}, {{ $interview->organisation }}</p>@endif
  </header>

  @if ($state === 'deleted')
    <section class="card">
      <h2>Deleted</h2>
      <p>This interview has been deleted: what you typed and pasted, the questions, the transcript and the feedback.</p>
    </section>
  @elseif ($state === 'preparing')
    <section class="card" id="waiting" data-status-url="{{ $statusUrl }}" data-researched="{{ $sources === [] ? '0' : '1' }}" aria-live="polite">
      <div class="waiting">
        <span class="spinner" aria-hidden="true"></span>
        @if ($researching && $sources === [])
          <p id="waiting-text">Looking up the organisation, then writing your questions. This usually takes a minute or two, and the page will update by itself.</p>
        @else
          <p id="waiting-text">Writing your questions. This usually takes about a minute, and the page will update by itself.</p>
        @endif
      </div>
    </section>
  @elseif ($state === 'failed')
    <section class="card">
      <h2>We couldn't set this interview up</h2>
      <p>Sorry, something went wrong on our side and this interview can't be run. Nothing you did caused it.</p>
    </section>
  @else
    <section class="card">
      <h2>Ready</h2>
      <p>Your interview is ready: {{ $questionCount }} {{ $questionCount === 1 ? 'question' : 'questions' }}, in about {{ $interview->minutes }} minutes.</p>
      @if ($general)
        <p class="note">We couldn't write questions from what you pasted this time, so this interview uses general questions for this kind of interview.</p>
      @else
        <p class="note">The questions were written by an AI from the advert{{ $interview->cv === null ? '' : ' and your CV' }}{{ $sources === [] ? '' : ', with background from the web pages listed below' }}.</p>
      @endif
      @if ($startUrl)
        <p><a class="button" href="{{ $startUrl }}">Start the interview</a></p>
      @endif
    </section>
  @endif

  @if ($state !== 'deleted')
    <section class="card">
      <dl class="facts">
        <div><dt>Advert</dt><dd>{{ $interview->advert === null ? 'Not given' : 'Given' }}</dd></div>
        <div><dt>CV</dt><dd>{{ $interview->cv === null ? 'Not given' : 'Given' }}</dd></div>
      </dl>
    </section>
  @endif

  @if ($sources !== [])
    @include('do-interview::partials.sources', ['sources' => $sources])
  @endif

  @if ($keeping !== null)
    @include('do-interview::partials.keeping', ['keeping' => $keeping])
  @endif

  <p><a href="{{ $createUrl }}">Set up another interview</a></p>
</main>
@endsection

@push('scripts')
@if ($state === 'preparing')
<script>
(() => {
  // Ask the server every few seconds whether the questions are ready.
  const box = document.getElementById('waiting');
  const GIVE_UP_MS = 15 * 60 * 1000;
  const began = Date.now();
  const timer = setInterval(async () => {
    if (Date.now() - began > GIVE_UP_MS) {
      clearInterval(timer);
      box.querySelector('.spinner').remove();
      document.getElementById('waiting-text').textContent = 'This is taking longer than it should. Come back to this page in a little while.';
      return;
    }
    try {
      const res = await fetch(box.dataset.statusUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      if (!res.ok) return;
      const body = await res.json();
      // Reload when the questions are ready, and once before that if research has finished, to show its sources.
      if ((body.status && body.status !== 'preparing') || (body.researched && box.dataset.researched === '0')) { clearInterval(timer); location.reload(); }
    } catch {}
  }, 3000);
})();
</script>
@endif
@endpush
