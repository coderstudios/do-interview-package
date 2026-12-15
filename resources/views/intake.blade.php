@extends('do-interview::layout')

@section('title', 'Set up a practice interview')

@section('content')
<main>
  <header>
    <h1>Set up a practice interview</h1>
    <p class="sub">Tell us about the job. Your interview's questions are written from what you give us here.</p>
  </header>

  @if ($errors->has('gate'))
    <section class="card errors" role="alert">
      <p>{{ $errors->first('gate') }}</p>
      <p>What you entered is still below, and nothing has been saved.</p>
    </section>
  @elseif ($errors->any())
    <section class="card errors" role="alert">
      <p>Some things need fixing before we can go on. They are marked below.</p>
    </section>
  @endif

  <form method="post" action="{{ $storeUrl }}" @if ($upload !== null) enctype="multipart/form-data" @endif novalidate>
    @csrf

    <section class="card">
      <h2>The job</h2>

      @if (count($scenarios) > 1)
        <div class="field">
          <label for="scenario">Kind of interview</label>
          <select id="scenario" name="scenario">
            @foreach ($scenarios as $name => $label)
              <option value="{{ $name }}" @selected(old('scenario') === $name)>{{ $label }}</option>
            @endforeach
          </select>
          @error('scenario')<p class="error">{{ $message }}</p>@enderror
        </div>
      @else
        <input type="hidden" name="scenario" value="{{ array_key_first($scenarios) }}">
      @endif

      <div class="field">
        <label for="organisation">Who is the interview with?</label>
        <p class="help" id="organisation-help">The employer, college or university.</p>
        <input type="text" id="organisation" name="organisation" value="{{ old('organisation') }}" maxlength="200" autocomplete="organization" aria-describedby="organisation-help" required>
        @error('organisation')<p class="error">{{ $message }}</p>@enderror
      </div>

      <div class="field">
        <label for="role">What is the job or course?</label>
        <input type="text" id="role" name="role" value="{{ old('role') }}" maxlength="200" required>
        @error('role')<p class="error">{{ $message }}</p>@enderror
      </div>

      <div class="field">
        <label for="advert">The advert{{ in_array('advert', $required, true) ? '' : ' (optional)' }}</label>
        <p class="help" id="advert-help">Paste the text of the job advert or the course description.</p>
        <textarea id="advert" name="advert" data-limit="{{ $limits['advert'] }}" aria-describedby="advert-help advert-count">{{ old('advert') }}</textarea>
        <p class="count" id="advert-count"></p>
        @error('advert')<p class="error">{{ $message }}</p>@enderror
      </div>
    </section>

    <section class="card">
      <h2>About you</h2>

      <div class="field">
        <label for="cv">Your CV{{ in_array('cv', $required, true) ? '' : ' (optional)' }}</label>
        @if ($upload !== null)
          <p class="help" id="cv-help">Paste the text of your CV or personal statement, or upload it below. Leave out anything you would rather not share, such as your address.</p>
        @else
          <p class="help" id="cv-help">Paste the text of your CV or personal statement. Text only: no file is uploaded. Leave out anything you would rather not share, such as your address.</p>
        @endif
        <textarea id="cv" name="cv" data-limit="{{ $limits['cv'] }}" aria-describedby="cv-help cv-count">{{ old('cv') }}</textarea>
        <p class="count" id="cv-count"></p>
        @error('cv')<p class="error">{{ $message }}</p>@enderror
      </div>

      @if ($upload !== null)
        <div class="field">
          <label for="cv_file">Or upload your CV</label>
          <p class="help" id="cv_file-help">A {{ $upload['kinds'] }} file, up to {{ $upload['max_megabytes'] }} MB and {{ $upload['max_pages'] }} pages. We read the text out of it and do not keep the file. If you upload a file, it is used in place of anything in the box above.</p>
          <input type="file" id="cv_file" name="cv_file" accept="{{ $upload['accept'] }}" data-max-bytes="{{ $upload['max_bytes'] }}" aria-describedby="cv_file-help cv_file-note">
          <p class="error" id="cv_file-note" role="status" hidden></p>
          @error('cv_file')<p class="error">{{ $message }}</p>@enderror
        </div>
      @endif

      <div class="field">
        <label for="worries">Anything you are worried about?{{ in_array('worries', $required, true) ? '' : ' (optional)' }}</label>
        <p class="help" id="worries-help">A question you dread, or something you want to get better at.</p>
        <textarea id="worries" name="worries" style="min-height:90px" data-limit="{{ $limits['worries'] }}" aria-describedby="worries-help worries-count">{{ old('worries') }}</textarea>
        <p class="count" id="worries-count"></p>
        @error('worries')<p class="error">{{ $message }}</p>@enderror
      </div>
    </section>

    <section class="card">
      <h2>Before you start</h2>

      <div class="field">
        <label class="check" for="saved">
          <input type="checkbox" id="saved" name="saved" value="1" @checked(old('saved'))>
          <span><b>Save this interview.</b> If you leave this unticked, what you give us here, the transcript and the feedback are deleted {{ $retention['unsaved_hours'] }} hours after your interview. If you tick it, they are kept for {{ $retention['saved_days'] }} days.</span>
        </label>
      </div>

      <div class="field">
        <p>How this works:</p>
        <ul class="plain">
          <li>What you give us here is sent to AI services, which write your questions and your feedback.</li>
          @if ($research)
            <li>An AI also looks up the organisation and the job or course on the web, to help write your questions. Your CV and the advert are not used for that.</li>
          @endif
          <li>The interview is a spoken conversation with an AI, not a person.</li>
        </ul>
      </div>

      <div class="field">
        <label class="check" for="consent">
          <input type="checkbox" id="consent" name="consent" value="1" @checked(old('consent')) required>
          <span>I understand, and I agree to this.</span>
        </label>
        @error('consent')<p class="error">{{ $message }}</p>@enderror
      </div>
    </section>

    <div><button type="submit">Save and continue</button></div>
  </form>

  @include('do-interview::partials.powered-by')
</main>
@endsection

@push('scripts')
<script>
(() => {
  // Shows how much of each box's limit is used. The server checks the limit too.
  const format = new Intl.NumberFormat('en-GB');
  document.querySelectorAll('textarea[data-limit]').forEach((box) => {
    const limit = Number(box.dataset.limit), out = document.getElementById(box.id + '-count');
    const show = () => {
      const used = box.value.length;
      out.textContent = used > limit ? `${format.format(used - limit)} ${used - limit === 1 ? 'character' : 'characters'} over the limit of ${format.format(limit)}` : `${format.format(used)} of ${format.format(limit)} characters`;
      out.classList.toggle('over', used > limit);
    };
    box.addEventListener('input', show);
    show();
  });

  // Says so at once when the chosen file is over the size limit, before a slow upload. The server checks too.
  const file = document.getElementById('cv_file');
  if (file) {
    const note = document.getElementById('cv_file-note'), most = Number(file.dataset.maxBytes);
    file.addEventListener('change', () => {
      const tooBig = file.files.length > 0 && file.files[0].size > most;
      if (tooBig) file.value = '';
      note.textContent = tooBig ? 'That file is too big, so it has not been added. Choose a smaller one, or paste your CV into the box instead.' : '';
      note.hidden = !tooBig;
    });
  }
})();
</script>
@endpush
