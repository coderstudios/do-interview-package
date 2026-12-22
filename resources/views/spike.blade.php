<!doctype html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="robots" content="noindex">
<title>Practice interview (voice spike)</title>
<style>
:root { color-scheme: light dark; --page: #f9f9f7; --surface: #fcfcfb; --surface-2: #f2f1ee; --ink: #0b0b0b; --ink-2: #52514e; --muted: #898781; --ring: rgba(11,11,11,.09); --accent: #2a78d6; --good: #0ca30c; --warn: #8a5a00; --bad: #b22a2a; }
@media (prefers-color-scheme: dark) { :root { --page: #0d0d0d; --surface: #1a1a19; --surface-2: #232321; --ink: #f0efec; --ink-2: #c3c2b7; --muted: #898781; --ring: rgba(255,255,255,.08); --accent: #3987e5; --good: #0ca30c; --warn: #fab219; --bad: #e66767; } }
* { box-sizing: border-box; }
body { margin: 0; background: var(--page); color: var(--ink); font: 15px/1.55 system-ui, -apple-system, "Segoe UI", sans-serif; padding: 24px 16px 48px; }
main { max-width: 760px; margin: 0 auto; display: grid; gap: 16px; }
h1 { font-size: 22px; margin: 0; letter-spacing: -0.01em; }
h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); margin: 0 0 10px; }
.card { background: var(--surface); border-radius: 12px; box-shadow: inset 0 0 0 1px var(--ring); padding: 18px 20px; }
.sub { color: var(--ink-2); margin: 4px 0 0; }
.facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin: 0; }
.facts dt { font-size: 12px; color: var(--muted); } .facts dd { margin: 2px 0 0; font-weight: 600; }
.bar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
button { font: inherit; border: 0; border-radius: 10px; padding: 10px 18px; cursor: pointer; font-weight: 600; }
button.primary { background: var(--accent); color: #fff; }
button.secondary { background: var(--surface-2); color: var(--ink); box-shadow: inset 0 0 0 1px var(--ring); }
button:disabled { opacity: .45; cursor: default; }
.status { display: inline-flex; align-items: center; gap: 8px; font-weight: 600; }
.dot { width: 10px; height: 10px; border-radius: 50%; background: var(--muted); }
.status.live .dot { background: var(--good); box-shadow: 0 0 0 4px color-mix(in srgb, var(--good) 25%, transparent); }
.status.error { color: var(--bad); } .status.error .dot { background: var(--bad); }
.timer { margin-left: auto; font-variant-numeric: tabular-nums; color: var(--ink-2); }
.hint { color: var(--warn); font-size: 13px; margin: 10px 0 0; min-height: 1em; }
.transcript { display: grid; gap: 10px; max-height: 420px; overflow: auto; }
.turn { padding: 10px 12px; border-radius: 10px; background: var(--surface-2); }
.turn.user { background: color-mix(in srgb, var(--accent) 12%, var(--surface)); }
.turn b { display: block; font-size: 12px; color: var(--muted); font-weight: 600; margin-bottom: 2px; }
.empty { color: var(--muted); }
details { font-size: 13px; color: var(--ink-2); }
details pre { white-space: pre-wrap; font: 12px ui-monospace, Menlo, monospace; max-height: 240px; overflow: auto; background: var(--surface-2); padding: 10px; border-radius: 8px; }
.disclosure { font-size: 13px; color: var(--ink-2); }
</style>
</head>
<body>
<main>
  <header>
    <h1>Practice interview</h1>
    <p class="sub">Voice spike (M0): {{ $brief->role }} at {{ $brief->organisation }}.</p>
  </header>

  <section class="card">
    <dl class="facts">
      <div><dt>Interviewer</dt><dd>{{ $brief->persona['name'] }}, {{ $brief->persona['style'] }}</dd></div>
      <div><dt>Questions</dt><dd>{{ count($brief->questions) }}</dd></div>
      <div><dt>Length limit</dt><dd>{{ intdiv($maxSeconds, 60) }} min {{ $maxSeconds % 60 ? ($maxSeconds % 60).' s' : '' }}</dd></div>
      <div><dt>Voice</dt><dd>{{ $provider }} · {{ $voiceName }}</dd></div>
    </dl>
    <p class="disclosure">This is an AI interviewer, for practice. It uses your microphone. Use headphones if you can, so the interviewer doesn't hear itself.</p>
  </section>

  <section class="card">
    <div class="bar">
      <button class="primary" id="start">Start interview</button>
      <button class="secondary" id="end" disabled>End</button>
      <span class="status" id="status"><span class="dot"></span><span id="status-text">Ready</span></span>
      <span class="timer" id="timer" aria-live="off">0:00 · $0.00</span>
    </div>
    <p class="hint" id="hint"></p>
    <p id="feedback" hidden style="margin:10px 0 0"><a id="feedback-link" href="#">See your feedback</a> (written by an AI, ready a minute or two after the interview ends)</p>
  </section>

  <section class="card">
    <h2>Transcript</h2>
    <div class="transcript" id="transcript" aria-live="polite"><p class="empty">The conversation appears here as you speak.</p></div>
    <div class="bar" style="margin-top:12px"><button class="secondary" id="download" disabled>Download transcript</button></div>
  </section>

  <details class="card"><summary>Event log (types only, for debugging the spike)</summary><pre id="log"></pre></details>
</main>
<audio id="remote" autoplay></audio>

<script>
(() => {
  'use strict';
  const MAX_SECONDS = {{ (int) $maxSeconds }};
  const PRICE_PER_MINUTE = {{ (float) $pricePerMinute }};
  // What the interviewer is told about the time, and when: it has no clock of its own. `opening`
  // goes with the note that starts the interview. Each of `notes` is sent once a session, when
  // that many seconds are left, in order.
  const TIME_NOTES = @json($timeNotes->toArray());
  // A context note is taken into account silently. An instruction is acted on at once: the last
  // note, the order to close, is one, so that the closing is spoken before the time runs out.
  const NOTE_EVENTS = { context: 'session.thinking.append', instruction: 'session.instructions.append' };
  const SESSION_URL = @json(route('do-interview.spike.session'));
  const CSRF = document.querySelector('meta[name="csrf-token"]').content;

  const $ = (id) => document.getElementById(id);
  const startBtn = $('start'), endBtn = $('end'), statusEl = $('status'), statusText = $('status-text');
  const timerEl = $('timer'), hintEl = $('hint'), transcriptEl = $('transcript'), logEl = $('log'), downloadBtn = $('download');

  let pc = null, dc = null, mic = null, startedAt = 0, tick = null, hardStop = null, usageSeconds = 0, kickoffTimer = null, notesSent = 0;
  // Where to tell the server this session ended, and why it did (finished, time_limit or connection_lost).
  let endedUrl = null, endReason = null, feedbackUrl = null;
  // The server keeps the transcript: the provider has none to fetch afterwards. Turns are posted
  // every few seconds, numbered from 0 within the session. `firstTurn` is where this session's
  // turns begin in `turns`, which also holds earlier sessions on this page for the download.
  const TURN_SPLIT_CHARS = 3000, TURNS_PER_POST = 50, POST_EVERY_MS = 5000;
  let turnsUrl = null, firstTurn = 0, postTimer = null, posting = false, lastTries = 0;
  const turns = [];

  function setStatus(text, cls) { statusText.textContent = text; statusEl.className = 'status' + (cls ? ' ' + cls : ''); }
  function log(line) { logEl.textContent += `${new Date().toLocaleTimeString('en-GB')}  ${line}\n`; logEl.scrollTop = logEl.scrollHeight; }
  function fmt(s) { return `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`; }
  function send(event) { if (dc && dc.readyState === 'open') { dc.send(JSON.stringify(event)); log(`→ ${event.type}`); } }

  function addDelta(speaker, e) {
    if (!e.delta) return;
    let last = turns.length > firstTurn ? turns[turns.length - 1] : null;
    // A new turn when the speaker changes, and when one turn has grown long, so no turn is too
    // long for the server to take.
    if (!last || last.speaker !== speaker || last.text.length >= TURN_SPLIT_CHARS) {
      last = { speaker, text: '', start_ms: null, end_ms: null, rev: 0, sentRev: 0 };
      turns.push(last);
    }
    last.text += e.delta;
    // Milliseconds from the start of the session, as the provider reports them.
    if (Number.isFinite(e.start_ms) && last.start_ms === null) last.start_ms = Math.max(0, Math.round(e.start_ms));
    if (Number.isFinite(e.end_ms)) last.end_ms = Math.max(0, Math.round(e.end_ms));
    last.rev++;
    render();
  }

  // The turns of this session that have changed since they were last saved.
  function unsavedTurns() {
    const batch = [];
    for (let i = firstTurn; i < turns.length && batch.length < TURNS_PER_POST; i++) {
      const t = turns[i];
      if (t.rev !== t.sentRev && t.text.trim()) batch.push({ turn: t, rev: t.rev, body: { seq: i - firstTurn, speaker: t.speaker, text: t.text, start_ms: t.start_ms, end_ms: t.end_ms } });
    }
    return batch;
  }

  // Posting a turn again replaces it on the server, so a turn is posted while it is still growing
  // and posted again when it has more. `closing` is for when the page is going away.
  function postTurns(closing) {
    if (!turnsUrl) return;
    const batch = unsavedTurns();
    if (!batch.length) return;
    const payload = batch.map((b) => b.body);
    if (closing && navigator.sendBeacon) {
      const form = new FormData();
      form.append('_token', CSRF);
      form.append('turns', JSON.stringify(payload));
      navigator.sendBeacon(turnsUrl, form);
      return;
    }
    if (posting) return;
    posting = true;
    let saved = false;
    const url = turnsUrl;
    fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({ turns: payload }),
      credentials: 'same-origin',
      keepalive: true,
    }).then((res) => {
      saved = res.ok;
      // Saved, or refused for good: either way these versions are not sent again. A busy server
      // (429 or 5xx) is tried again on the next tick.
      if (res.ok || (res.status >= 400 && res.status < 500 && res.status !== 429)) batch.forEach((b) => { b.turn.sentRev = b.rev; });
      if (!res.ok) log(`transcript not saved (${res.status})`);
      // The session is not ours, or its transcript has closed: stop posting.
      if ([403, 404, 409].includes(res.status) && turnsUrl === url) turnsUrl = null;
    }).catch(() => log('transcript not saved (network)')).finally(() => {
      posting = false;
      if (!unsavedTurns().length) return;
      // More was waiting than one post holds, or more was said meanwhile: carry on. After a
      // failure the timer tries again; once the session is over there is no timer, so try a few
      // more times and then stop.
      if (saved) postTurns();
      else if (!postTimer && lastTries-- > 0) setTimeout(postTurns, 2000);
    });
  }
  function render() {
    transcriptEl.innerHTML = '';
    for (const t of turns) {
      const div = document.createElement('div');
      div.className = 'turn ' + t.speaker;
      const b = document.createElement('b'); b.textContent = t.speaker === 'user' ? 'You' : 'Interviewer';
      div.append(b, document.createTextNode(t.text));
      transcriptEl.append(div);
    }
    transcriptEl.scrollTop = transcriptEl.scrollHeight;
    downloadBtn.disabled = turns.length === 0;
  }

  // The server keeps the record of each session. It works out the time used from its own clock,
  // so the page sends only the reason. Sending it twice is harmless.
  function reportEnded(reason, closing) {
    if (!endedUrl) return;
    const url = endedUrl;
    if (closing && navigator.sendBeacon) {
      // A beacon can't set headers, so the CSRF token goes in the form.
      const form = new FormData();
      form.append('_token', CSRF);
      form.append('reason', reason);
      navigator.sendBeacon(url, form);
      return;
    }
    endedUrl = null;
    fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({ reason }),
      credentials: 'same-origin',
      keepalive: true,
    }).then(async (res) => {
      log(`ended reported (${res.status})`);
      // The server may have ended the session itself, at the time limit. Its record is the true one.
      const record = await res.json().catch(() => ({}));
      if (record.end_reason === 'time_limit') setStatus('Time limit reached');
    }).catch(() => log('ended not reported'));
  }

  function onEvent(msg) {
    let e;
    try { e = JSON.parse(msg.data); } catch { return; }
    if (!['session.input_transcript.delta', 'session.output_transcript.delta', 'session.usage.updated'].includes(e.type)) log(`← ${e.type}`);
    switch (e.type) {
      case 'session.started':
        setStatus('Live', 'live');
        startedAt = performance.now();
        tick = setInterval(updateTimer, 500);
        // Silent context asking the interviewer to open. If it does not speak, the user can say hello.
        send({ type: 'session.thinking.append', delegation_id: null, content: 'The candidate has joined and is listening. Begin the interview now with your greeting and the disclosure. ' + TIME_NOTES.opening });
        kickoffTimer = setTimeout(() => { if (!turns.length) hintEl.textContent = "If the interviewer hasn't spoken, say hello to begin."; }, 6000);
        break;
      case 'session.input_transcript.delta': addDelta('user', e); break;
      case 'session.output_transcript.delta': hintEl.textContent = ''; addDelta('interviewer', e); break;
      case 'session.usage.updated': if (e.usage && typeof e.usage.seconds === 'number') usageSeconds = e.usage.seconds; break;
      case 'session.delegation.created':
        // The spike has no backend. Give silent context so the interviewer carries on.
        send({ type: 'session.thinking.append', delegation_id: e.delegation && e.delegation.id, content: 'No further information is available. Continue the interview.' });
        break;
      case 'session.paused': setStatus('Paused (standby)'); break;
      case 'session.resumed': setStatus('Live', 'live'); break;
      case 'session.closed':
        if (e.usage && typeof e.usage.seconds === 'number') usageSeconds = e.usage.seconds;
        log(`  reason: ${e.reason || 'unknown'}`);
        if (e.reason === 'expired') endReason = 'time_limit';
        teardown(endReason === 'time_limit' ? 'Time limit reached' : 'Finished');
        break;
      case 'error':
        log(`  ${e.error && e.error.code ? e.error.code : ''} ${e.error && e.error.message ? e.error.message : ''}`);
        break;
    }
  }

  function updateTimer() {
    const elapsed = (performance.now() - startedAt) / 1000;
    const billed = Math.max(usageSeconds, elapsed);
    timerEl.textContent = `${fmt(elapsed)} of ${fmt(MAX_SECONDS)} · $${(billed / 60 * PRICE_PER_MINUTE).toFixed(2)}`;
    // Each note is sent once. If the clock has passed more than one, only the latest is sent.
    const left = MAX_SECONDS - elapsed;
    let due = null;
    while (notesSent < TIME_NOTES.notes.length && left <= TIME_NOTES.notes[notesSent].seconds_before_end) due = TIME_NOTES.notes[notesSent++];
    if (due && left > 0) send({ type: NOTE_EVENTS[due.kind] || NOTE_EVENTS.context, delegation_id: null, content: due.message });
    if (elapsed >= MAX_SECONDS && !hardStop) {
      hintEl.textContent = 'Time is up. The interviewer is finishing.';
      endReason = 'time_limit';
      // The provider lets a reply under way finish, then confirms with session.closed.
      send({ type: 'session.close' });
      // If the provider doesn't confirm, cut the connection anyway so billing can't run on.
      hardStop = setTimeout(() => teardown('Time limit reached'), 10000);
    }
  }

  function waitForIce(peer) {
    if (peer.iceGatheringState === 'complete') return Promise.resolve();
    return new Promise((resolve) => {
      const done = () => { if (peer.iceGatheringState === 'complete') { peer.removeEventListener('icegatheringstatechange', done); resolve(); } };
      peer.addEventListener('icegatheringstatechange', done);
      setTimeout(resolve, 3000);
    });
  }

  async function start() {
    startBtn.disabled = true;
    endedUrl = endReason = turnsUrl = null;
    notesSent = 0;
    firstTurn = turns.length;
    hintEl.textContent = '';
    setStatus('Asking for your microphone…');
    try {
      mic = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
      pc = new RTCPeerConnection();
      pc.ontrack = (ev) => { $('remote').srcObject = ev.streams[0]; };
      pc.onconnectionstatechange = () => { log(`connection: ${pc.connectionState}`); if (pc.connectionState === 'failed') { endReason = 'connection_lost'; teardown('Connection lost', true); } };
      mic.getTracks().forEach((t) => pc.addTrack(t, mic));
      dc = pc.createDataChannel('oai-events');
      dc.addEventListener('message', onEvent);

      setStatus('Connecting…');
      await pc.setLocalDescription(await pc.createOffer());
      await waitForIce(pc);

      const res = await fetch(SESSION_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
        body: JSON.stringify({ sdp: pc.localDescription.sdp }),
        credentials: 'same-origin',
      });
      const body = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(body.message || (res.status === 429 ? 'Too many sessions started this hour.' : `The server returned ${res.status}.`));
      endedUrl = body.ended_url || null;
      turnsUrl = body.turns_url || null;
      feedbackUrl = body.feedback_url || null;
      $('feedback').hidden = true;
      postTimer = setInterval(postTurns, POST_EVERY_MS);
      log(`session ${body.session_id} (${body.provider})`);
      await pc.setRemoteDescription({ type: 'answer', sdp: body.sdp });
      endBtn.disabled = false;
    } catch (err) {
      teardown(err && err.message ? err.message : 'Could not start', true);
    }
  }

  function teardown(reason, isError) {
    clearInterval(tick); clearTimeout(hardStop); clearTimeout(kickoffTimer); clearInterval(postTimer);
    tick = hardStop = kickoffTimer = postTimer = null;
    // The last words first, then the end. The server takes turns for a minute after the end.
    lastTries = 3;
    postTurns();
    if (dc) { try { dc.close(); } catch {} }
    if (pc) { try { pc.close(); } catch {} }
    if (mic) mic.getTracks().forEach((t) => t.stop());
    dc = pc = mic = null;
    // A session that stopped on an error, with no other cause known, counts as a lost connection.
    reportEnded(endReason || (isError ? 'connection_lost' : 'finished'));
    setStatus(reason, isError ? 'error' : '');
    if (feedbackUrl) { $('feedback-link').href = feedbackUrl; $('feedback').hidden = false; feedbackUrl = null; }
    startBtn.disabled = false; startBtn.textContent = 'Start again';
    endBtn.disabled = true;
  }

  startBtn.addEventListener('click', start);
  endBtn.addEventListener('click', () => { endBtn.disabled = true; endReason = endReason || 'finished'; send({ type: 'session.close' }); hardStop = setTimeout(() => teardown('Finished'), 10000); });
  downloadBtn.addEventListener('click', () => {
    const text = turns.map((t) => `${t.speaker === 'user' ? 'You' : 'Interviewer'}: ${t.text.trim()}`).join('\n\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
    a.download = `practice-interview-${new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-')}.txt`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
  // Closing the page ends the session without the person pressing End.
  window.addEventListener('pagehide', () => { if (dc) send({ type: 'session.close' }); postTurns(true); reportEnded(endReason || 'connection_lost', true); });
})();
</script>
</body>
</html>
