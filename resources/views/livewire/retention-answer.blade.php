<div>
    @if ($check && $framed)
        <x-filament::section>@include ('filament.partials.retention-question')</x-filament::section>
    @elseif ($check)
        @include ('filament.partials.retention-question')
    @endif
</div>
