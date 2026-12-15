{{-- The pages research read for this interview. $sources is a list of ['url' => ..., 'site' => ...]
     from ResearchPack::sources(): http and https addresses only. They were found by an AI on the
     open web, so every link is marked as one this site does not vouch for. --}}
<section class="card" id="sources">
  <h2>Where the background came from</h2>
  <p>An AI searched the web for this organisation and role, to help write your questions. These are the pages it took facts from. Web pages can be wrong or out of date, so check anything that matters.</p>
  <ul class="sources">
    @foreach ($sources as $source)
      <li><a href="{{ $source['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $source['site'] }}</a></li>
    @endforeach
  </ul>
</section>
