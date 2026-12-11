@props(['deck' => null, 'colors' => [], 'showBoxes' => false])
@if($deck || $colors)
    <span class="unsanctioned-pair">
        @foreach($deck ? str_split($deck['pair']) : $colors as $color)
            <span class="unsanctioned-color" data-color="{{ $color }}">
                <x-mana-symbol :color="$color" />
                {{ \App\Services\UnsanctionedDraw::color($color) }}@if($showBoxes && $deck) · {{ __('Box') }} {{ chr(64 + $deck['boxes'][$color]) }}@endif
            </span>
        @endforeach
    </span>
@endif
