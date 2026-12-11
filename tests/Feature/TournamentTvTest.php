<?php

use App\Enums\RoundMatchResult;
use App\Enums\Status;
use App\Models\Group;
use App\Models\Tournament;
use App\Models\User;
use Livewire\Livewire;

function tvEvent(string $format = 'sealed'): array
{
    $event = Tournament::create(['name' => 'TV Night', 'format' => $format, 'group_id' => Group::firstOrCreate(['name' => 'Friends'])->id, 'status' => Status::OPEN]);
    $players = collect(['Alex', 'Sam', 'Chris'])->map(fn ($name) => $event->users()->create(['user_id' => User::factory()->create(['name' => $name])->id]));

    return [$event, $players];
}

test('the TV page is public through the invitation and contains no participation or organizer controls', function () {
    [$event] = tvEvent();
    $this->get(route('play', $event->invite_token))->assertDontSee('href="'.route('tv').'"', false);
    $this->get(route('play.tv', $event->invite_token))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Anmeldung läuft')->assertSee('Alex')->assertDontSee('data-tv-music-form', false)->assertSee('Musik am Handy')
        ->assertSee('strict-origin-when-cross-origin')->assertDontSee('wire:click')->assertDontSee('data-device-participant');
    $this->get('/play/not-a-token/tv')->assertNotFound();
    $this->get('/play/not-a-token/tv/state')->assertNotFound();
    $this->post(route('play.tv.state', $event->invite_token))->assertStatus(405);
});

test('TV refreshes reveal new rounds, scores, shared winners and final state without private tokens', function () {
    [$event, $players] = tvEvent();
    $players[0]->forceFill(['recovery_hash' => hash('sha256', 'private-return-token')])->save();
    $event->update(['status' => Status::IN_PROGRESS]);
    $round = $event->rounds()->create(['round' => 1]);
    $match = $round->matches()->create(['player_a_id' => $players[0]->id, 'player_b_id' => $players[1]->id, 'timer_ends_at' => now()->addMinutes(50)]);
    $bye = $round->matches()->create(['player_a_id' => $players[2]->id, 'result' => RoundMatchResult::TWOZERO]);
    $state = $this->getJson(route('play.tv.state', $event->invite_token))->assertOk()->assertJsonPath('closed', false)->json();
    expect($state['html'])->toContain('Runde 1', 'data-tv-deadline', 'Freilos')->not->toContain('recovery_hash', hash('sha256', 'private-return-token'));
    expect($state['serverTime'])->toBeInt();
    $match->update(['result' => RoundMatchResult::TWOZERO]);
    $event->update(['status' => Status::CLOSED]);
    $html = $this->getJson(route('play.tv.state', $event->invite_token))->assertJsonPath('closed', true)->json('html');
    expect($html)->toContain('Endstand', 'Geteilter Turniersieg', 'Alex &amp; Chris')->not->toContain('data-tv-deadline');
});

test('commander TV tables show every seat and the recorded points and escape player names', function () {
    [$event, $players] = tvEvent('commander');
    $players[0]->user->update(['name' => '<script>alert(1)</script>']);
    $event->update(['status' => Status::IN_PROGRESS]);
    $round = $event->rounds()->create(['round' => 1]);
    $match = $round->matches()->create(['player_a_id' => $players[0]->id, 'player_b_id' => $players[1]->id]);
    $match->players()->attach($players->pluck('id')->all());
    $match->update(['commander_scores' => [$players[0]->id => 0, $players[1]->id => 3, $players[2]->id => 0]]);
    $html = $this->getJson(route('play.tv.state', $event->invite_token))->assertOk()->json('html');
    expect($html)->toContain('COMMANDER', 'Sam', 'Chris', '3 P', '&lt;script&gt;')->not->toContain('<script>');
});

test('the permanent TV address waits for the first tournament and links from the homepage', function () {
    $this->get(route('tv'))->assertOk()->assertSee('Noch kein Turnier vorhanden')->assertSee('data-automatic="1"', false);
    $this->getJson(route('tv.state'))->assertOk()->assertJsonPath('closed', false)->assertJsonPath('playUrl', route('home', ['home' => 1]));
    $this->get(route('home'))->assertDontSee('href="'.route('tv').'"', false);
    [$event] = tvEvent();
    $this->getJson(route('tv.state'))->assertJsonPath('playUrl', route('play', $event->invite_token));
});

test('automatic TV selects the newest running event before a newer non-running event', function () {
    [$old] = tvEvent();
    $old->update(['name' => 'Older running', 'status' => Status::IN_PROGRESS, 'created_at' => now()->subDays(3)]);
    [$running] = tvEvent();
    $running->update(['name' => 'Newest running', 'status' => Status::IN_PROGRESS, 'created_at' => now()->subDays(2)]);
    [$latest] = tvEvent();
    $latest->update(['name' => 'Latest event', 'created_at' => now()->subDay()]);
    $this->get(route('tv'))->assertOk()->assertSee('Newest running')->assertDontSee('Older running')->assertDontSee('Latest event');
    $this->getJson(route('tv.state'))->assertJsonPath('playUrl', route('play', $running->invite_token));
    $running->update(['status' => Status::CLOSED]);
    $this->getJson(route('tv.state'))->assertJsonPath('playUrl', route('play', $old->invite_token));
    $old->update(['status' => Status::CLOSED]);
    $this->getJson(route('tv.state'))->assertJsonPath('playUrl', route('play', $latest->invite_token))->assertJsonPath('closed', false);
    $latest->update(['status' => Status::CLOSED]);
    $this->get(route('tv'))->assertOk()->assertSee('Latest event')->assertSee('data-automatic="1"', false);
    $this->getJson(route('tv.state'))->assertJsonPath('closed', true);
    [$next] = tvEvent();
    $next->update(['name' => 'New evening', 'status' => Status::IN_PROGRESS]);
    $this->getJson(route('tv.state'))->assertJsonPath('closed', false)->assertJsonPath('title', 'New evening · TV · Arcane Table');
    // The old invitation-specific TV URL remains pinned to that event.
    $pinned = $this->get(route('play.tv', $old->invite_token))->assertOk();
    expect($pinned->getContent())->toContain('<h1>Older running</h1>')->not->toContain('<h1>New evening</h1>');
});

test('the TV selector offers automatic and watched events to guests, and every event to organizers', function () {
    [$private] = tvEvent();
    $private->update(['name' => 'Invite only']);
    [$visible] = tvEvent();
    $visible->update(['name' => 'Visible event', 'status' => Status::IN_PROGRESS]);
    [$alternate] = tvEvent();
    $alternate->update(['name' => 'Second event']);

    $this->get(route('tv'))->assertOk()
        ->assertSee('data-tv-picker', false)
        ->assertSee('value="'.route('tv').'"', false)
        ->assertSee('value="'.route('play.tv', $visible->invite_token).'"', false)
        ->assertDontSee($private->invite_token)
        ->assertDontSee($alternate->invite_token);

    $this->get(route('play.tv', $alternate->invite_token))->assertOk();
    $choices = $this->getJson(route('tv.state'))->assertOk()->json('choices');
    expect(array_column($choices, 'url'))->toBe([
        route('tv'), route('play.tv', $alternate->invite_token), route('play.tv', $visible->invite_token),
    ]);
    $this->get(route('play.tv', $alternate->invite_token))->assertSee('data-automatic="0"', false);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('tv'))->assertOk()->assertSee('value="'.route('play.tv', $private->invite_token).'"', false);
});

test('automatic TV breaks matching creation timestamps by newest ID and ignores scheduled dates', function () {
    [$first] = tvEvent();
    [$last] = tvEvent();
    $first->update(['name' => 'Future scheduled event', 'created_at' => now(), 'scheduled_on' => now()->addMonth()->format('Y-m-d')]);
    $last->update(['name' => 'Newest created event', 'created_at' => $first->created_at, 'scheduled_on' => now()->subMonth()->format('Y-m-d')]);
    $this->getJson(route('tv.state'))->assertJsonPath('playUrl', route('play', $last->invite_token));
});

test('participants send shared TV music from their phone and can stop or replay the same link', function () {
    [$event, $players] = tvEvent();
    $this->actingAs($players[0]->user);
    $this->get(route('play', $event->invite_token))->assertSee('TV-Musik steuern');
    $remote = Livewire::test(App\Livewire\Tournament::class, ['tournament' => $event])
        ->set('tvYoutube', 'https://youtu.be/dQw4w9WgXcQ')->call('controlTvMusic')->assertHasNoErrors();
    $revision = $event->fresh()->tv_music_revision;
    $this->getJson(route('tv.state'))->assertJsonPath('music.url', 'https://www.youtube.com/embed/dQw4w9WgXcQ?playsinline=1')
        ->assertJsonPath('music.revision', $revision);
    $this->get(route('tv'))->assertSee('data-music=', false)->assertSee($revision);
    $remote->call('controlTvMusic');
    expect($event->fresh()->tv_music_revision)->not->toBe($revision);
    $remote->call('controlTvMusic', true);
    $this->getJson(route('tv.state'))->assertJsonPath('music.url', null);
});

test('TV music accepts recovered participants and rejects observers and participants of older tournaments', function () {
    [$old, $oldPlayers] = tvEvent();
    [$event, $players] = tvEvent();
    Livewire::test(App\Livewire\Tournament::class, ['tournament' => $event])->call('controlTvMusic', true)->assertForbidden();
    $this->actingAs($oldPlayers[0]->user);
    Livewire::test(App\Livewire\Tournament::class, ['tournament' => $old])->call('controlTvMusic', true)->assertForbidden();
    auth()->logout();
    $players[0]->forceFill(['recovery_hash' => hash('sha256', 'phone-token')])->save();
    $this->withSession(['participants.'.$event->id => ['id' => $players[0]->id, 'token' => 'phone-token']]);
    Livewire::test(App\Livewire\Tournament::class, ['tournament' => $event])
        ->set('tvYoutube', 'https://youtube.com/playlist?list=PL1234567890_abcd')->call('controlTvMusic')->assertHasNoErrors();
    expect($event->fresh()->tv_youtube_url)->toContain('videoseries?list=PL1234567890_abcd');
    // Selection changes revoke the old phone's control immediately.
    tvEvent();
    Livewire::test(App\Livewire\Tournament::class, ['tournament' => $event])->call('controlTvMusic', true)->assertForbidden();
});

test('invalid music destinations cannot replace the shared player', function () {
    [$event, $players] = tvEvent();
    $this->actingAs($players[0]->user);
    foreach (['javascript:alert(1)', 'https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ', 'https://youtube.com/watch?v[]=bad', 'https://youtube.com:8443/watch?v=dQw4w9WgXcQ'] as $link) {
        Livewire::test(App\Livewire\Tournament::class, ['tournament' => $event])
            ->set('tvYoutube', $link)->call('controlTvMusic')->assertHasErrors('tvYoutube');
    }
    expect($event->fresh()->tv_youtube_url)->toBeNull();
});
