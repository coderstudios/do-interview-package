{{-- The host's "Powered by" line, if it has switched one on. The link tells the other site nothing:
     no referrer (this page's address holds an id), and nothing added to the address. --}}
@php($poweredBy = \CoderStudios\DoInterview\Support\PoweredBy::line())
@if ($poweredBy !== null)
  <p class="powered-by">
    @if ($poweredBy['url'] !== null)
      <a href="{{ $poweredBy['url'] }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ $poweredBy['label'] }}</a>
    @else
      {{ $poweredBy['label'] }}
    @endif
  </p>
@endif
