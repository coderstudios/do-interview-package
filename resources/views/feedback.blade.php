@extends('do-interview::layout')

@section('title', 'Interview feedback')

@section('content')
<main data-state="{{ $state }}">
  <header>
    <h1>Your interview feedback</h1>
    <p class="sub">This feedback was written by an AI. It can be wrong, so treat it as a starting point and not a verdict.</p>
  </header>

  @if ($state === 'deleted')
    <section class="card">
      <h2>Deleted</h2>
      <p>This interview has been deleted. Its transcript and feedback are gone.</p>
    </section>
  @elseif ($state === 'in_progress' || $state === 'pending')
    <section class="card" id="waiting" data-status-url="{{ $statusUrl }}" aria-live="polite">
      <div class="waiting">
        <span class="spinner" aria-hidden="true"></span>
        <p id="waiting-text">{{ $state === 'pending' ? 'Writing your feedback. This usually takes a minute or two, and the page will update by itself.' : 'This interview hasn\'t finished yet. Your feedback will appear here after it ends.' }}</p>
      </div>
    </section>
  @elseif ($state === 'too_short')
    <section class="card">
      <h2>Not enough to go on</h2>
      <p>There wasn't enough said in this interview to give useful feedback. Try again, and answer each question in a few sentences.</p>
    </section>
  @elseif ($state === 'failed')
    <section class="card">
      <h2>No feedback this time</h2>
      <p>Sorry, something went wrong and the feedback for this interview could not be written.@if ($turns !== []) Your transcript is below.@endif</p>
    </section>
  @elseif ($state === 'none')
    <section class="card">
      <h2>No feedback</h2>
      <p>There is no feedback for this interview.</p>
    </section>
  @elseif ($report['distressed'] ?? false)
    <section class="card">
      <p>{{ $report['message'] ?? '' }}</p>
      <p class="note">Nothing in this session has been scored.</p>
    </section>
  @else
    @if (($report['summary'] ?? '') !== '')
      <section class="card">
        <h2>Summary</h2>
        <p>{{ $report['summary'] }}</p>
      </section>
    @endif

    <section class="card">
      <h2>Your answers</h2>
      @forelse ($report['answers'] ?? [] as $answer)
        <div class="answer">
          <h3>{{ $answer['question'] }}</h3>
          @if ($answer['quoted'] ?? false)
            <blockquote>{{ $answer['quote'] }}</blockquote>
          @else
            <p class="note">No quote from your answer is shown here.</p>
          @endif
          @if (($answer['scores'] ?? []) !== [])
            <ul class="scores">
              @foreach ($answer['scores'] as $score)
                <li>{{ \Illuminate\Support\Str::of($score['tag'])->replace(['_', '-'], ' ')->ucfirst() }} <b>{{ $score['score'] }}</b> out of 5</li>
              @endforeach
            </ul>
          @endif
          @if (($answer['landed'] ?? '') !== '')
            <p><span class="label">What landed:</span> {{ $answer['landed'] }}</p>
          @endif
          @if (($answer['vague'] ?? '') !== '')
            <p><span class="label">What was vague:</span> {{ $answer['vague'] }}</p>
          @endif
        </div>
      @empty
        <p>The feedback could not be matched to the interview's questions.</p>
      @endforelse
    </section>

    <section class="card">
      <h2>How you spoke</h2>
      <dl class="facts">
        <div><dt>Words spoken</dt><dd>{{ $report['delivery']['words'] ?? 0 }}</dd></div>
        <div><dt>Pace</dt><dd>{{ isset($report['delivery']['words_per_minute']) ? 'About '.$report['delivery']['words_per_minute'].' words a minute' : 'Not measured' }}</dd></div>
        <div><dt>Filler words</dt><dd>{{ $report['delivery']['filler_count'] ?? 0 }}</dd></div>
      </dl>
      @if (($report['delivery']['fillers'] ?? []) !== [])
        <p class="note">@foreach ($report['delivery']['fillers'] as $filler => $count)“{{ $filler }}” {{ $count }}{{ $loop->last ? '' : ', ' }}@endforeach</p>
      @endif
      @if (($report['delivery']['comment'] ?? '') !== '')
        <p>{{ $report['delivery']['comment'] }}</p>
      @endif
      <p class="note">These numbers are counted from the transcript, so they are close but not exact.</p>
    </section>

    @if ($report['stronger_answer'] ?? null)
      <section class="card">
        <h2>A stronger answer</h2>
        <h3>{{ $report['stronger_answer']['question'] }}</h3>
        <p class="stronger">{{ $report['stronger_answer']['text'] }}</p>
        <p class="note">This uses only what you said. Anything in [square brackets] is a gap for you to fill with your own facts.</p>
      </section>
    @endif

    @if (($report['practise'] ?? []) !== [])
      <section class="card">
        <h2>Things to practise</h2>
        <ol>
          @foreach ($report['practise'] as $item)
            <li>{{ $item }}</li>
          @endforeach
        </ol>
      </section>
    @endif
  @endif

  @if ($turns !== [])
    <section class="card">
      <h2>Transcript</h2>
      <div class="transcript">
        @foreach ($turns as $turn)
          <div class="turn {{ $turn['speaker'] === 'user' ? 'user' : '' }}"><b>{{ $turn['speaker'] === 'user' ? 'You' : 'Interviewer' }}</b>{{ $turn['text'] }}</div>
        @endforeach
      </div>
    </section>
  @endif

  @if ($sources !== [])
    @include('do-interview::partials.sources', ['sources' => $sources])
  @endif

  @if ($keeping !== null)
    @include('do-interview::partials.keeping', ['keeping' => $keeping])
  @endif

  @include('do-interview::partials.powered-by')
</main>
@endsection

@push('scripts')
@if ($state === 'in_progress' || $state === 'pending')
<script>
(() => {
  // Ask the server every few seconds whether the report is ready, and load it when it is.
  const box = document.getElementById('waiting');
  const started = @json($state);
  const GIVE_UP_MS = 20 * 60 * 1000;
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
      if (body.status && body.status !== started) { clearInterval(timer); location.reload(); }
    } catch {}
  }, 3000);
})();
</script>
@endif
@endpush
