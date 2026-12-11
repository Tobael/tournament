<div class="tv-draw-stage" data-color="{{ $reveal['color'] }}" role="status">
    <header class="tv-draw-heading">
        <p>{{ $reveal['slot'] === 0 ? __('Erste Farbe') : __('Zweite Farbe') }}</p>
        <h2>{{ $tournament->users->find($reveal['player'])?->user->name }}</h2>
    </header>
    <div class="tv-draw-visual">
        <div class="tv-riffle" aria-hidden="true">
            @foreach(range(0, 11) as $card)
                <span class="tv-riffle-card" style="--card: {{ $card }}; --depth: {{ intdiv($card, 2) }}; --side: {{ $card % 2 ? 1 : -1 }}"></span>
            @endforeach
        </div>
        <div class="tv-mana-reveal">
            <x-mana-symbol :color="$reveal['color']" />
            <strong>{{ \App\Services\UnsanctionedDraw::color($reveal['color']) }}</strong>
        </div>
    </div>
</div>
