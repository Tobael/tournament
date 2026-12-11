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

test('a nine-player ceremony reveals one color at a time and packs nine unique decks before round one', function () {
    Cache::flush();
    Http::fake(['api.scryfall.com/sets' => Http::response(['data' => []])]);
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(Tournaments::class)->call('openCreateModal')
        ->set('name', 'Unsanctioned Night')->set('format', 'unsanctioned')
        ->assertSet('roundLimit', 4)
        ->set('unsanctionedUnusedPair', 'WU')->call('createTournament')->assertHasNoErrors();

    $tournament = Tournament::firstOrFail();
    User::factory()->count(9)->create()->each(fn ($player) => $tournament->users()->create(['user_id' => $player->id]));
    $page = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $page->call('startNextRound')->assertHasErrors('deckDraw');
    $page->call('drawUnsanctionedDecks')->assertHasNoErrors();
    $draw = $tournament->refresh()->unsanctioned_draw;
    expect($draw['colors'])->toHaveCount(1);
    expect($draw['reveals'][0]['slot'])->toBe(0);
    $this->getJson(route('play.tv.state', $tournament->invite_token))
        ->assertOk()->assertSee($draw['revision'])->assertSee('tv-riffle-card')->assertSee('mana-symbol');

    for ($i = 1; $i < 9; $i++) {
        $page->call('drawNextColor')->assertHasNoErrors();
    }
    $review = $tournament->refresh()->unsanctioned_draw;
    expect($review['stage'])->toBe('review');
    expect($review['colors'])->toHaveCount(9);
    expect(collect($review['colors'])->every(fn ($colors) => count($colors) === 1))->toBeTrue();
    $page->call('startNextRound', $review['revision'])->assertHasErrors('deckDraw');

    $page->call('startSecondColors')->assertHasNoErrors();
    for ($i = 1; $i < 9; $i++) {
        $page->call('drawNextColor')->assertHasNoErrors();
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
    $page->call('startNextRound', $finished['revision'])->assertHasNoErrors()->assertSee('unsanctioned-pair', false);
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

test('players can keep or redraw only their own eligible color and the organizer can override a keep', function () {
    $organizer = User::factory()->admin()->create();
    $this->actingAs($organizer);
    $tournament = Tournament::factory()->create(['format' => 'unsanctioned', 'status' => Status::OPEN, 'group_id' => Group::factory()]);
    [$playerA, $playerB] = User::factory()->count(2)->create()->map(fn ($user) => $tournament->users()->create(['user_id' => $user->id]));
    $page = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $page->call('drawUnsanctionedDecks')->call('drawNextColor')->assertHasNoErrors();
    $first = $tournament->refresh()->unsanctioned_draw['colors'];
    $this->actingAs($playerA->user);
    $myPage = Livewire::test(TournamentPage::class, ['tournament' => $tournament]);
    $myPage->assertSee('Meine Farbe neu mischen');
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])->call('startSecondColors')->assertForbidden();
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])->call('redrawPlayerColor', $playerB->id, 0, $first[$playerB->id][0])->assertForbidden();
    $myPage->call('redrawPlayerColor', $playerA->id, 0, $first[$playerA->id][0])->assertHasNoErrors();
    $draw = $tournament->refresh()->unsanctioned_draw;
    expect($draw['colors'][$playerA->id][0])->not->toBe($first[$playerA->id][0]);
    expect($draw['colors'][$playerB->id])->toBe($first[$playerB->id]);
    $myPage->call('redrawPlayerColor', $playerA->id, 0, $first[$playerA->id][0])->assertHasErrors('deckDraw');
    $current = $draw['colors'][$playerA->id][0];
    $myPage->call('keepMyDeckColor', 0, $current)->assertHasNoErrors()->assertSee('Farbe bestätigt');
    $myPage->call('redrawPlayerColor', $playerA->id, 0, $current)->assertStatus(422);

    $this->actingAs($organizer);
    $page->call('redrawPlayerColor', $playerA->id, 0, $current)->assertHasNoErrors();
    $page->call('startSecondColors')->call('drawNextColor')->assertHasNoErrors();
    $draw = $tournament->refresh()->unsanctioned_draw;
    expect(array_unique($draw['used'][$playerA->id]))->toHaveCount(4);
    expect($draw['kept'][$playerA->id][0] ?? false)->toBeFalse();

    $this->actingAs($playerB->user);
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->call('redrawPlayerColor', $playerB->id, 1, $draw['colors'][$playerB->id][1])->assertHasNoErrors();
    $redrawn = $tournament->refresh()->unsanctioned_draw;
    expect($redrawn['colors'][$playerB->id][0])->toBe($draw['colors'][$playerB->id][0]);
    expect($redrawn['colors'][$playerB->id][1])->not->toBe($draw['colors'][$playerB->id][1]);
    expect($redrawn['assignments'][$playerA->id]['pair'])->toBe($draw['assignments'][$playerA->id]['pair']);
});

test('the draw fails cleanly with too few boxes and is invalidated when another player joins', function () {
    $this->actingAs(User::factory()->admin()->create());
    $tournament = Tournament::factory()->create([
        'format' => 'unsanctioned',
        'status' => Status::OPEN,
        'unsanctioned_boxes' => 1,
        'group_id' => Group::factory(),
    ]);
    User::factory()->count(3)->create()->each(fn ($player) => $tournament->users()->create(['user_id' => $player->id]));

    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->call('drawUnsanctionedDecks')->assertHasErrors('deckDraw');
    expect($tournament->refresh()->unsanctioned_draw)->toBeNull();

    $tournament->update(['unsanctioned_boxes' => 4]);
    Livewire::test(TournamentPage::class, ['tournament' => $tournament])
        ->call('drawUnsanctionedDecks')->assertHasNoErrors();
    $this->actingAs(User::factory()->create())
        ->post(route('play.join', $tournament->invite_token))->assertRedirect();
    expect($tournament->refresh()->unsanctioned_draw)->toBeNull();
});
