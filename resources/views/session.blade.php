@extends('do-interview::layout')

@section('title', 'Your practice interview')

@push('styles')
<style>
ul.points { margin: 0 0 18px; padding-left: 20px; display: grid; gap: 6px; }
.ai-note { margin: 0 0 14px; font-weight: 600; }
.stage { display: grid; justify-items: center; gap: 4px; padding: 8px 0 16px; text-align: center; }
.status { display: inline-flex; align-items: center; gap: 8px; font-weight: 600; color: var(--ink-2); }
.dot { width: 10px; height: 10px; border-radius: 50%; background: var(--muted); }
[data-state="live"] .dot { background: #0ca30c; box-shadow: 0 0 0 4px color-mix(in srgb, #0ca30c 25%, transparent); }
.timer { font-size: 56px; line-height: 1.1; font-weight: 700; font-variant-numeric: tabular-nums; margin: 0; letter-spacing: -0.02em; }
.timer.low { color: var(--bad); }
.timer-label { color: var(--muted); font-size: 14px; }
.caption { min-height: 3.2em; margin: 0 0 12px; color: var(--ink-2); text-align: center; }
.hint { min-height: 1.5em; margin: 0 0 12px; text-align: center; font-size: 14px; }
.actions { display: grid; }
button.secondary { background: var(--surface-2); color: var(--ink); box-shadow: inset 0 0 0 1px var(--ring); }
button:disabled { opacity: .45; cursor: default; }
#start, #end { width: 100%; padding: 16px 20px; font-size: 17px; }
.choice { display: flex; flex-wrap: wrap; gap: 10px; margin: 0 0 12px; }
</style>
@endpush

@section('content')
<main id="session" data-state="ready">
  <header>
    <h1>Your practice interview</h1>
    <p class="sub">{{ $interview->role }}, {{ $interview->organisation }}</p>
  </header>

  @if ($refusal !== null)
  {{-- The host's gate said no. Its reason is shown instead of the start, before the microphone is asked for. --}}
  <section class="card errors" role="alert">
    <p>{{ $refusal }}</p>
    <p><a href="{{ $interviewUrl }}">Back to your interview</a></p>
  </section>
  @else
  <section class="card" id="before">
    <h2>Before you start</h2>
    <ul class="points">
      <li><strong>{{ $interviewer }}, your interviewer, is an AI and not a person.</strong> This is practice, and nothing you say is shared with an employer.</li>
      <li>There are {{ $questionCount }} {{ $questionCount === 1 ? 'question' : 'questions' }}, and the interview lasts up to {{ (int) ceil($seconds / 60) }} minutes. It stops by itself when the time is up.</li>
      <li>It uses your microphone. Your browser will ask you to allow it.</li>
      <li>Use headphones if you can, so the interviewer doesn't hear itself.</li>
      <li>Keep this page open and on the screen. The interview ends if you switch to another app or tab, or lock your screen.</li>
      @if ($audioDownload)
        {{-- The page changes this line if the browser turns out not to be able to record. --}}
        <li id="recording-note">When the interview ends you can download a recording of it. The recording is made in this browser and is never sent to us, and it is removed from this page once you download it or skip it.</li>
      @endif
    </ul>
    <div class="actions"><button type="button" id="start">Start the interview</button></div>
    <p class="error" id="problem" role="alert" hidden></p>
  </section>

  <section class="card" id="live" hidden>
    <p class="ai-note">You are talking to an AI interviewer, for practice.</p>
    <div class="stage">
      <span class="status" role="status"><span class="dot" aria-hidden="true"></span><span id="status-text">Connecting…</span></span>
      <p class="timer" id="timer" role="timer" aria-live="off">{{ sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) }}</p>
      <span class="timer-label">left</span>
    </div>
    {{-- What the interviewer is saying, for anyone who can't hear it well. --}}
    <p class="caption" id="caption"></p>
    <p class="hint" id="hint"></p>
    @if ($audioDownload)
      <p class="hint" id="recording-live" hidden></p>
    @endif
    <div class="actions"><button type="button" class="secondary" id="end" disabled>End the interview</button></div>
  </section>

  <section class="card" id="after" hidden aria-live="polite">
    <h2>Interview ended</h2>
    <p id="after-text"></p>
    @if ($audioDownload)
      {{-- The recording is in this browser's memory only. The person takes it or leaves it, and then it is gone. --}}
      <div id="recording" hidden>
        <p id="recording-text">A recording of this interview is ready. It is only in this browser and has not been sent to us. Download it now, or skip it and it is gone.</p>
        <div class="choice" id="recording-choice">
          <button type="button" id="download">Download the recording</button>
          <button type="button" class="secondary" id="skip">Skip</button>
        </div>
      </div>
    @endif
    <p><a class="button" id="feedback-link" href="#" hidden>See your feedback</a></p>
    <p><a href="{{ $interviewUrl }}">Back to your interview</a></p>
  </section>
  @endif
</main>
@if ($refusal === null)
<audio id="remote" autoplay playsinline></audio>
@endif
@endsection

@if ($refusal === null)
@push('scripts')
<script>
(() => {
  'use strict';
  const START_URL = @json($startUrl);
  const CSRF = @json(csrf_token());
  // The channel the voice service sends its events on. The server names it.
  const DATA_CHANNEL = @json($dataChannel);
  let secondsAllowed = {{ (int) $seconds }};
  // What the interviewer is told about the time, and when: it has no clock of its own. `opening`
  // goes with the note that starts the interview. Each of `notes` is sent once, when that many
  // seconds are left, in order. Start may change them, with the length.
  let timeNotes = @json($timeNotes->toArray());
  // A context note is taken into account silently. An instruction is acted on at once: the last
  // note, the order to close, is one, so that the closing is spoken before the time runs out.
  const NOTE_EVENTS = { context: 'session.thinking.append', instruction: 'session.instructions.append' };
  // At the time limit the page asks the voice service to close, which lets a reply under way
  // finish, and waits this long for it to confirm. Kept under the server's stop grace (15 seconds
  // by default), so the page's own close still arrives first.
  const CLOSE_WAIT_MS = 10000;

  const $ = (id) => document.getElementById(id);
  const main = $('session'), startBtn = $('start'), endBtn = $('end'), problemEl = $('problem');
  const statusText = $('status-text'), timerEl = $('timer'), hintEl = $('hint'), captionEl = $('caption'), remote = $('remote');

  const GENERIC = 'The interview could not start. Try again in a moment.';
  const UNSUPPORTED = "This browser can't run a spoken interview on this page. Use an up-to-date browser, on an address that starts with https.";
  const ENDINGS = {
    finished: 'The interview has finished.',
    time_limit: 'Time is up, so the interview has ended.',
    connection_lost: 'The connection dropped, so the interview has ended. What you said up to then has been kept.',
    background: 'The interview ended because this page went into the background or the screen locked. What you said up to then has been kept.',
  };

  let pc = null, dc = null, mic = null, wakeLock = null;
  let startedAt = 0, tick = null, hardStop = null, kickoffTimer = null, postTimer = null;
  // Where to tell the server this session ended, and why it did. One session to a page load.
  let endedUrl = null, turnsUrl = null, feedbackUrl = null, endReason = null, over = false, wentAway = false, notesSent = 0;
  // The server keeps the transcript: the voice service has none to fetch afterwards. Turns are
  // posted every few seconds, numbered from 0.
  const TURN_SPLIT_CHARS = 3000, TURNS_PER_POST = 50, POST_EVERY_MS = 5000;
  let inflight = null, lastTries = 0;
  const turns = [];

  const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

@if ($audioDownload)
  // A recording for the person's own download. The microphone and the interviewer's voice are
  // mixed into one stream and recorded into this page's memory. Nothing here makes a request: the
  // recording never leaves the browser except as the file the person chooses to save.
  const tape = (() => {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    const KINDS = [['audio/webm;codecs=opus', 'webm'], ['audio/webm', 'webm'], ['audio/mp4', 'm4a'], ['audio/ogg;codecs=opus', 'ogg']];
    const kind = window.MediaRecorder && AudioCtx && typeof MediaRecorder.isTypeSupported === 'function'
      ? KINDS.find(([mime]) => MediaRecorder.isTypeSupported(mime)) : null;
    let ctx = null, mixed = null, recorder = null, chunks = [];

    function close() {
      if (recorder) { recorder.ondataavailable = recorder.onstop = null; try { if (recorder.state !== 'inactive') recorder.stop(); } catch {} }
      if (ctx) { try { ctx.close(); } catch {} }
      ctx = mixed = recorder = null;
    }

    return {
      supported: Boolean(kind),
      // Called inside the tap on Start, so the browser lets the audio run.
      prepare() {
        if (!kind) return;
        close();
        chunks = [];
        try { ctx = new AudioCtx(); mixed = ctx.createMediaStreamDestination(); } catch { ctx = mixed = null; }
      },
      // Add a voice to the mix: the microphone, then the interviewer when it arrives.
      add(stream) {
        if (!ctx || !stream) return;
        try { ctx.createMediaStreamSource(stream).connect(mixed); if (ctx.state === 'suspended') ctx.resume().catch(() => {}); } catch {}
      },
      // Start recording. Returns whether a recording is being made.
      begin() {
        if (!ctx) return false;
        if (recorder) return true;
        try {
          recorder = new MediaRecorder(mixed.stream, { mimeType: kind[0], audioBitsPerSecond: 64000 });
          recorder.ondataavailable = (e) => { if (e.data && e.data.size) chunks.push(e.data); };
          recorder.start(1000);
          return true;
        } catch { recorder = null; return false; }
      },
      // Stop recording. Resolves with whether there is anything to download.
      end() {
        return new Promise((resolve) => {
          if (!recorder || recorder.state === 'inactive') { close(); return resolve(chunks.length > 0); }
          const done = () => { close(); resolve(chunks.length > 0); };
          recorder.onstop = done;
          setTimeout(done, 2000);
          try { recorder.stop(); } catch { done(); }
        });
      },
      // Hand the recording to the browser as a file, and keep nothing.
      download() {
        if (!chunks.length) return;
        const url = URL.createObjectURL(new Blob(chunks, { type: kind[0].split(';')[0] }));
        chunks = [];
        const day = new Date();
        const link = document.createElement('a');
        link.href = url;
        link.download = `practice-interview-${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}.${kind[1]}`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        // The browser has the file by now. Let go of the page's copy.
        setTimeout(() => URL.revokeObjectURL(url), 60000);
      },
      discard() { close(); chunks = []; },
    };
  })();
  if (!tape.supported) $('recording-note').textContent = "This browser can't record, so there will be no recording to download. The interview itself works as normal.";
@else
  const tape = null;
@endif

  const fmt = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;
  function send(event) { if (dc && dc.readyState === 'open') dc.send(JSON.stringify(event)); }

  function setState(state) {
    main.dataset.state = state;
    $('before').hidden = state !== 'ready';
    $('live').hidden = state !== 'connecting' && state !== 'live';
    $('after').hidden = state !== 'ended';
  }

  function addDelta(speaker, e) {
    if (!e.delta) return;
    let last = turns.length ? turns[turns.length - 1] : null;
    // A new turn when the speaker changes, and when one turn has grown long, so no turn is too
    // long for the server to take.
    if (!last || last.speaker !== speaker || last.text.length >= TURN_SPLIT_CHARS) {
      last = { speaker, text: '', start_ms: null, end_ms: null, rev: 0, sentRev: 0 };
      turns.push(last);
    }
    last.text += e.delta;
    // Milliseconds from the start of the session, as the voice service reports them.
    if (Number.isFinite(e.start_ms) && last.start_ms === null) last.start_ms = Math.max(0, Math.round(e.start_ms));
    if (Number.isFinite(e.end_ms)) last.end_ms = Math.max(0, Math.round(e.end_ms));
    last.rev++;
    if (speaker === 'interviewer') captionEl.textContent = last.text.length > 280 ? '…' + last.text.slice(-280) : last.text;
  }

  // The turns that have changed since they were last saved.
  function unsavedTurns() {
    const batch = [];
    for (let i = 0; i < turns.length && batch.length < TURNS_PER_POST; i++) {
      const t = turns[i];
      if (t.rev !== t.sentRev && t.text.trim()) batch.push({ turn: t, rev: t.rev, body: { seq: i, speaker: t.speaker, text: t.text, start_ms: t.start_ms, end_ms: t.end_ms } });
    }
    return batch;
  }

  // Posting a turn again replaces it on the server, so a turn is posted while it is still growing
  // and posted again when it has more. `closing` is for when the page is going away: a beacon
  // still leaves then, and a fetch may not.
  function postTurns(closing) {
    if (!turnsUrl) return Promise.resolve();
    if (closing === true && navigator.sendBeacon) {
      const batch = unsavedTurns();
      if (batch.length) {
        const form = new FormData();
        form.append('_token', CSRF);
        form.append('turns', JSON.stringify(batch.map((b) => b.body)));
        navigator.sendBeacon(turnsUrl, form);
      }
      return Promise.resolve();
    }
    if (inflight) return inflight;
    const batch = unsavedTurns();
    if (!batch.length) return Promise.resolve();
    let saved = false;
    const url = turnsUrl;
    inflight = fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({ turns: batch.map((b) => b.body) }),
      credentials: 'same-origin',
      keepalive: true,
    }).then((res) => {
      saved = res.ok;
      // Saved, or refused for good: either way these versions are not sent again. A busy server
      // (429 or 5xx) is tried again on the next tick.
      if (res.ok || (res.status >= 400 && res.status < 500 && res.status !== 429)) batch.forEach((b) => { b.turn.sentRev = b.rev; });
      // The session is not ours, or its transcript has closed: stop posting.
      if ([403, 404, 409].includes(res.status) && turnsUrl === url) turnsUrl = null;
    }).catch(() => {}).then(() => {
      inflight = null;
      if (!unsavedTurns().length) return;
      // More was waiting than one post holds, or more was said meanwhile: carry on. After a
      // failure the timer tries again; once the session is over there is no timer, so try a few
      // more times and then stop.
      if (saved) return postTurns();
      if (!postTimer && lastTries-- > 0) return wait(2000).then(() => postTurns());
    });
    return inflight;
  }

  // The server keeps the record of each session. It works out the time used from its own clock,
  // and it closes the voice service's session itself, so the page sends only the reason.
  function reportEnded(reason, closing) {
    if (!endedUrl) return Promise.resolve();
    const url = endedUrl;
    if (closing === true && navigator.sendBeacon) {
      // A beacon can't set headers, so the CSRF token goes in the form.
      const form = new FormData();
      form.append('_token', CSRF);
      form.append('reason', reason);
      navigator.sendBeacon(url, form);
      return Promise.resolve();
    }
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({ reason }),
      credentials: 'same-origin',
      keepalive: true,
    }).catch(() => {});
  }

  // What the voice service's events mean. A service with different events needs its own version
  // of this function.
  function onEvent(msg) {
    let e;
    try { e = JSON.parse(msg.data); } catch { return; }
    switch (e.type) {
      case 'session.started':
        begin();
        // Silent context asking the interviewer to open. If it does not speak, the person can say hello.
        send({ type: 'session.thinking.append', delegation_id: null, content: 'The candidate has joined and is listening. Begin the interview now with your greeting and the disclosure. ' + timeNotes.opening });
        kickoffTimer = setTimeout(() => { if (!turns.length) hintEl.textContent = "If the interviewer hasn't spoken, say hello to begin."; }, 6000);
        break;
      case 'session.input_transcript.delta': addDelta('user', e); break;
      case 'session.output_transcript.delta': hintEl.textContent = ''; addDelta('interviewer', e); break;
      case 'session.delegation.created':
        // There is nothing to look up. Give silent context so the interviewer carries on.
        send({ type: 'session.thinking.append', delegation_id: e.delegation && e.delegation.id, content: 'No further information is available. Continue the interview.' });
        break;
      case 'session.paused': statusText.textContent = 'Paused'; break;
      case 'session.resumed': statusText.textContent = 'Live'; break;
      case 'session.closed':
        if (e.reason === 'expired') endReason = 'time_limit';
        finish(endReason === 'time_limit' ? 'time_limit' : 'finished');
        break;
    }
  }

  // The conversation is under way: show the clock.
  function begin() {
    if (startedAt || over) return;
    startedAt = performance.now();
    setState('live');
    statusText.textContent = 'Live';
    tick = setInterval(updateTimer, 500);
    updateTimer();
@if ($audioDownload)
    if (tape.supported) {
      $('recording-live').textContent = tape.begin()
        ? 'Recording in this browser, for you to download at the end.'
        : 'No recording is being made: this browser could not record. The interview carries on as normal.';
      $('recording-live').hidden = false;
    }
@endif
  }

  function updateTimer() {
    const left = Math.max(0, secondsAllowed - (performance.now() - startedAt) / 1000);
    timerEl.textContent = fmt(Math.ceil(left));
    timerEl.classList.toggle('low', left <= 60);
    sendTimeNote(left);
    if (left <= 0 && !hardStop) {
      hintEl.textContent = 'Time is up. The interviewer is finishing.';
      endReason = 'time_limit';
      send({ type: 'session.close' });
      // The service's session.closed ends the page as soon as the closing words are spoken.
      hardStop = setTimeout(() => finish('time_limit'), CLOSE_WAIT_MS);
    }
  }

  // Tell the interviewer how the time is going. Each note is sent once. If the clock has passed
  // more than one since the last look, only the latest is sent: the earlier ones are out of date.
  function sendTimeNote(left) {
    let due = null;
    while (notesSent < timeNotes.notes.length && left <= timeNotes.notes[notesSent].seconds_before_end) due = timeNotes.notes[notesSent++];
    if (due && left > 0) send({ type: NOTE_EVENTS[due.kind] || NOTE_EVENTS.context, delegation_id: null, content: due.message });
  }

  function waitForIce(peer) {
    if (peer.iceGatheringState === 'complete') return Promise.resolve();
    return new Promise((resolve) => {
      const done = () => { if (peer.iceGatheringState === 'complete') { peer.removeEventListener('icegatheringstatechange', done); resolve(); } };
      peer.addEventListener('icegatheringstatechange', done);
      setTimeout(resolve, 3000);
    });
  }

  function micProblem(err) {
    const name = err && err.name;
    if (name === 'NotAllowedError' || name === 'SecurityError') return "The microphone is blocked. Allow the microphone for this site in your browser's settings, then try again.";
    if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'No microphone was found. Plug one in or use another device, then try again.';
    if (name === 'NotReadableError' || name === 'AbortError') return 'The microphone could not be used. Another app may be using it. Close that app, then try again.';
    return 'The microphone could not be used. Try again, or use another browser.';
  }

  // Keep the screen on, where the browser can. A phone that dims and locks would end the interview.
  async function keepAwake() {
    try { if ('wakeLock' in navigator) wakeLock = await navigator.wakeLock.request('screen'); } catch {}
  }

  function release() {
    clearInterval(tick); clearTimeout(hardStop); clearTimeout(kickoffTimer); clearInterval(postTimer);
    tick = hardStop = kickoffTimer = postTimer = null;
    if (dc) { try { dc.close(); } catch {} }
    if (pc) { try { pc.close(); } catch {} }
    if (mic) mic.getTracks().forEach((t) => t.stop());
    if (wakeLock) { try { wakeLock.release(); } catch {} }
    dc = pc = mic = wakeLock = null;
  }

  // Nothing started: say why, and let the person try again.
  function failStart(message) {
    release();
    if (tape) tape.discard();
    setState('ready');
    problemEl.textContent = message;
    problemEl.hidden = false;
    startBtn.disabled = false;
    startBtn.textContent = 'Try again';
  }

  // A plain message of ours, safe to show. Anything else that goes wrong gets the general one.
  function plain(message) { const e = new Error(message); e.plain = true; return e; }

  async function start() {
    startBtn.disabled = true;
    problemEl.hidden = true;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.RTCPeerConnection) return failStart(UNSUPPORTED);
    // Asked for inside the tap, so the browser lets the interviewer's voice play when it arrives.
    remote.play().catch(() => {});
    if (tape) tape.prepare();
    try {
      mic = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
    } catch (err) {
      return failStart(micProblem(err));
    }

    setState('connecting');
    statusText.textContent = 'Connecting…';
    keepAwake();
    try {
      pc = new RTCPeerConnection();
      pc.ontrack = (ev) => { remote.srcObject = ev.streams[0]; remote.play().catch(() => {}); if (tape) tape.add(ev.streams[0]); };
      pc.onconnectionstatechange = () => {
        if (!pc) return;
        if (pc.connectionState === 'connected') begin();
        if (pc.connectionState === 'failed') { endReason = 'connection_lost'; finish('connection_lost'); }
      };
      mic.getTracks().forEach((t) => pc.addTrack(t, mic));
      if (tape) tape.add(mic);
      if (DATA_CHANNEL) {
        dc = pc.createDataChannel(DATA_CHANNEL);
        dc.addEventListener('message', onEvent);
      }
      await pc.setLocalDescription(await pc.createOffer());
      await waitForIce(pc);

      const res = await fetch(START_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
        body: JSON.stringify({ sdp: pc.localDescription.sdp }),
        credentials: 'same-origin',
      });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (res.status === 429) throw plain('You have started several interviews in the last hour. Wait a while, then try again.');
        if (res.status === 419) throw plain('This page has been open for a long time. Reload it, then try again.');
        if (res.status === 409) throw plain('This interview is not ready to start. Go back to your interview and check it.');
        if (res.status === 403 && body.refused && body.message) throw plain(body.message);
        throw plain(res.status === 502 && body.message ? body.message : GENERIC);
      }
      endedUrl = body.ended_url || null;
      turnsUrl = body.turns_url || null;
      feedbackUrl = body.feedback_url || null;
      if (Number.isFinite(body.seconds_allowed) && body.seconds_allowed > 0) secondsAllowed = body.seconds_allowed;
      if (body.time_notes && Array.isArray(body.time_notes.notes)) timeNotes = body.time_notes;
      // The person left while the session was being set up: end it now, not when they come back.
      if (wentAway || document.visibilityState === 'hidden') { endReason = 'connection_lost'; return finish('background'); }
      postTimer = setInterval(postTurns, POST_EVERY_MS);
      await pc.setRemoteDescription({ type: 'answer', sdp: body.sdp });
      endBtn.disabled = false;
    } catch (err) {
      // With a session open on the server, this is a lost connection. Without one, nothing started.
      if (endedUrl) { endReason = endReason || 'connection_lost'; finish('connection_lost'); } else failStart(err && err.plain ? err.message : GENERIC);
    }
  }

  // The session is over. Save the last words, tell the server, and show what happens next.
  function finish(kind, closing) {
    if (over) return;
    over = true;
    const hadClock = tick !== null;
    // Stopped before the microphone is let go, so that it ends cleanly.
    const taped = tape ? tape.end() : Promise.resolve(false);
    release();
    // The server takes turns for a minute after the end, so the last words still arrive.
    lastTries = 3;
    const saved = postTurns(closing);
    const reported = reportEnded(endReason || (kind === 'finished' || kind === 'time_limit' ? 'finished' : 'connection_lost'), closing);

    const normal = kind === 'finished' || kind === 'time_limit';
    // After a normal end the page goes on to the feedback, once the server has the last of it.
    const onward = normal && feedbackUrl && closing !== true;
    const to = feedbackUrl;
    const settled = Promise.race([Promise.all([saved, reported]), wait(4000)]);
    const showLink = () => { if (to) { $('feedback-link').href = to; $('feedback-link').hidden = false; } };
    const moveOn = () => {
      if (!onward) return showLink();
      $('after-text').textContent = ENDINGS[kind] + ' Taking you to your feedback.';
      settled.then(() => { window.location.assign(to); });
    };

    $('after-text').textContent = ENDINGS[kind];
    setState('ended');
    if (hadClock) timerEl.textContent = '0:00';

    taped.then((ready) => {
      if (!ready) return moveOn();
@if ($audioDownload)
      // With a recording, the person first takes it or skips it. Leaving the page would lose it, so
      // nothing moves on by itself and the link to the feedback waits for their choice.
      $('recording').hidden = false;
      $('download').focus();
      $('download').addEventListener('click', () => {
        tape.download();
        $('recording-choice').hidden = true;
        $('recording-text').textContent = 'The recording has been downloaded and removed from this page.';
        showLink();
      }, { once: true });
      $('skip').addEventListener('click', () => {
        tape.discard();
        $('recording-choice').hidden = true;
        $('recording-text').textContent = 'The recording has been discarded.';
        moveOn();
      }, { once: true });
@endif
    });
  }

  startBtn.addEventListener('click', start);
  endBtn.addEventListener('click', () => {
    endBtn.disabled = true;
    statusText.textContent = 'Ending…';
    endReason = endReason || 'finished';
    send({ type: 'session.close' });
    // The server closes the voice service's session too, so there is no need to wait long.
    hardStop = setTimeout(() => finish('finished'), 1500);
  });

  // A page in the background can't keep an interview going: on a phone the microphone and the
  // timers stop, while the voice service's session, which costs money, carries on. So end it.
  function leave() {
    if (over) return;
    if (!endedUrl) { wentAway = true; return; }
    endReason = 'connection_lost';
    send({ type: 'session.close' });
    finish('background', true);
  }
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') leave(); else if (!endedUrl) wentAway = false; });
  window.addEventListener('pagehide', leave);
})();
</script>
@endpush
@endif
