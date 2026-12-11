<?php

use App\Enums\RoundMatchResult;
use App\Enums\Status;
use App\Livewire\Tournament as TournamentPage;
use App\Livewire\Tournaments;
use App\Models\Group;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function acceptCurrentJumpstartColor($page, Tournament $tournament): void
{
    $draw = $tournament->refresh()->unsanctioned_draw;
    ['player' => $player, 'slot' => $slot] = $draw['pending'];
    $page->call('acceptDeckColor', $player, $slot, $draw['colors'][$player][$slot])->assertHasNoErrors();
}

test('a nine-player ceremony reveals one color at a time and packs nine unique decks before round one', function () {
    Cache::flush();
    Http::fake(['api.scryfall.com/sets' => Http::response(['data' => []])]);
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(Tournaments::class)->call('openCreateModal')
        ->set('name', 'Unsanctioned Night')->set('format', 'jumpstart')
        ->assertSet('roundLimit', 4)
        ->set('excludedPair', 'WU')->call('createTournament')->assertHasNoErrors();

    $tournament = Tournament::firstOrFail();
    User::factory()->count(9)->create()->each(fn ($player) => $tournament->users()->create(['user_id' => $player->id]));
    $page = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $page->call('startNextRound')->assertHasErrors('deckDraw');
    $page->call('beginDeckDraw')->assertHasNoErrors();
    $draw = $tournament->refresh()->unsanctioned_draw;
    expect($draw['colors'])->toHaveCount(1);
    expect($draw['reveals'][0]['slot'])->toBe(0);
    $this->getJson(route('play.tv.state', $tournament->invite_token))
        ->assertOk()->assertSee($draw['revision'])->assertSee('tv-riffle-card')->assertSee('mana-symbol');

    $page->call('drawNextColor')->assertHasErrors('deckDraw');
    acceptCurrentJumpstartColor($page, $tournament);
    for ($i = 1; $i < 9; $i++) {
        $page->call('drawNextColor')->assertHasNoErrors();
        acceptCurrentJumpstartColor($page, $tournament);
    }
    $review = $tournament->refresh()->unsanctioned_draw;
    expect($review['stage'])->toBe('review');
    expect($review['colors'])->toHaveCount(9);
    expect(collect($review['colors'])->every(fn ($colors) => count($colors) === 1))->toBeTrue();
    $page->call('startNextRound', $review['revision'])->assertHasErrors('deckDraw');

    $page->call('startSecondColors')->assertHasNoErrors();
    acceptCurrentJumpstartColor($page, $tournament);
    for ($i = 1; $i < 9; $i++) {
        $page->call('drawNextColor')->assertHasNoErrors();
        acceptCurrentJumpstartColor($page, $tournament);
    }
    $finished = $tournament->refresh()->unsanctioned_draw;
    $assignments = collect($finished['assignments']);
    expect($finished['stage'])->toBe('complete');
    expect(array_column($finished['reveals'], 'slot'))->toBe([...array_fill(0, 9, 0), ...array_fill(0, 9, 1)]);
    $normalized = $assignments->map(function ($deck) {
        $colors = str_split($deck['pair']);
        sort($colors);

        return implode($colors);
    });
    expect($normalized->unique())->toHaveCount(9)->not->toContain('UW');
    $halves = $assignments->flatMap(fn ($deck) => collect($deck['boxes'])->map(fn ($box, $color) => $box.$color)->values());
    expect($halves->unique())->toHaveCount(18);
    expect($assignments->filter(fn ($deck) => count(array_unique($deck['boxes'])) > 1))->toHaveCount(1);

    $page->call('startNextRound', $review['revision'])->assertHasErrors('deckDraw');
    $page->call('startNextRound', $finished['revision'])->assertHasNoErrors()->assertSee('half-deck-pair', false);
    $round = $tournament->refresh()->currentRound();
    expect($round->matches)->toHaveCount(5);
    expect($round->matches->whereNull('player_b_id'))->toHaveCount(1);
    foreach ($round->matches->whereNotNull('player_b_id') as $match) {
        $match->update(['result' => RoundMatchResult::TWOONE]);
    }
    expect($tournament->fresh()->standings()->pluck('points')->all())->toBe([3, 3, 3, 3, 3, 0, 0, 0, 0]);
    $page->call('startNextRound')->assertHasNoErrors();
    expect($tournament->refresh()->unsanctioned_draw)->toBe($finished);
    $player = array_key_first($finished['colors']);
    $page->call('redrawPlayerColor', $player, 1, $finished['colors'][$player][1])->assertStatus(422);
});

test('the pending player can accept or reshuffle immediately and uses one reshuffle across both passes', function () {
    $organizer = User::factory()->admin()->create();
    $this->actingAs($organizer);
    $tournament = Tournament::factory()->create(['format' => 'jumpstart', 'status' => Status::OPEN, 'group_id' => Group::factory()]);
    User::factory()->count(2)->create()->each(fn ($user) => $tournament->users()->create(['user_id' => $user->id]));
    $page = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $page->call('beginDeckDraw')->assertHasNoErrors();
    $draw = $tournament->refresh()->unsanctioned_draw;
    [$first, $second] = $draw['players'];
    $initial = $draw['colors'][$first][0];

    $this->actingAs($tournament->users()->findOrFail($second)->user);
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->assertDontSee('Deine erste Farbe')->call('acceptDeckColor', $first, 0, $initial)->assertForbidden();

    $this->actingAs($tournament->users()->findOrFail($first)->user);
    $phone = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $phone->assertSee('Deine erste Farbe')->assertSee('Akzeptieren')->assertSee('Mischen');
    $phone->call('redrawPlayerColor', $first, 0, $initial)->assertHasNoErrors()->assertDontSee('Deine erste Farbe');
    $replacement = $tournament->refresh()->unsanctioned_draw;
    expect($replacement['colors'][$first][0])->not->toBe($initial);
    expect($replacement)->not->toHaveKey('pending');
    $phone->call('redrawPlayerColor', $first, 0, $replacement['colors'][$first][0])->assertHasErrors('deckDraw');

    $this->actingAs($organizer);
    $page->call('drawNextColor')->assertHasNoErrors();
    acceptCurrentJumpstartColor($page, $tournament);
    $page->call('startSecondColors')->assertHasNoErrors();

    $this->actingAs($tournament->users()->findOrFail($first)->user);
    $secondColor = $tournament->refresh()->unsanctioned_draw['colors'][$first][1];
    $phone = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $phone->assertSee('Deine zweite Farbe')->assertSee('Du hast bereits einmal neu gemischt.');
    $phone->call('redrawPlayerColor', $first, 1, $secondColor)->assertHasErrors('deckDraw');
    $phone->call('acceptDeckColor', $first, 1, $secondColor)->assertHasNoErrors()->assertDontSee('Deine zweite Farbe');

    $this->actingAs($organizer);
    $page->call('drawNextColor')->assertHasNoErrors();
    $pending = $tournament->refresh()->unsanctioned_draw;
    $page->call('redrawPlayerColor', $second, 1, $pending['colors'][$second][1])->assertHasNoErrors();
    $finished = $tournament->refresh()->unsanctioned_draw;
    expect($finished['stage'])->toBe('complete');
    expect($finished['colors'][$first])->toBe($pending['colors'][$first]);
    expect($finished['colors'][$second][1])->not->toBe($pending['colors'][$second][1]);
    expect(array_unique($finished['used'][$first]))->toHaveCount(3);
    expect(array_unique($finished['used'][$second]))->toHaveCount(3);
});

test('the draw fails cleanly with too few boxes and is invalidated when another player joins', function () {
    $this->actingAs(User::factory()->admin()->create());
    $tournament = Tournament::factory()->create([
        'format' => 'jumpstart',
        'status' => Status::OPEN,
        'unsanctioned_boxes' => 1,
        'group_id' => Group::factory(),
    ]);
    User::factory()->count(3)->create()->each(fn ($player) => $tournament->users()->create(['user_id' => $player->id]));

    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->call('beginDeckDraw')->assertHasErrors('deckDraw');
    expect($tournament->refresh()->unsanctioned_draw)->toBeNull();

    $tournament->update(['unsanctioned_boxes' => 4]);
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->call('beginDeckDraw')->assertHasNoErrors();
    $this->actingAs(User::factory()->create())
        ->post(route('play.join', $tournament->invite_token))->assertRedirect();
    expect($tournament->refresh()->unsanctioned_draw)->toBeNull();
});
