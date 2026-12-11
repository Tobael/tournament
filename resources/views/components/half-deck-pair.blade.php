@props(['deck' => null, 'colors' => [], 'showBoxes' => false])
@if($deck || $colors)
    <span class="half-deck-pair">
        @foreach($deck ? str_split($deck['pair']) : $colors as $color)
            <span class="half-deck-color" data-color="{{ $color }}">
                <x-mana-symbol :color="$color" />
                {{ \App\Services\JumpstartDraw::color($color) }}@if($showBoxes && $deck) · {{ __('Box') }} {{ chr(64 + $deck['boxes'][$color]) }}@endif
            </span>
        @endforeach
    </span>
@endif
