<?php

namespace App\Livewire;

use App\Enums\RoundMatchResult;
use App\Enums\Status;
use App\Models\RoundMatch;
use App\Services\CommanderTournamentService;
use App\Services\SwissTournamentService;
use App\Services\TvMusic;
use App\Services\UnsanctionedDraw;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

class Tournament extends Component
{
    public \App\Models\Tournament $tournament;

    public string $tvYoutube = '';

    public function controlTvMusic(bool $stop = false): void
    {
        $this->tournament->refresh();
        abort_unless($this->tournament->participant() && \App\Models\Tournament::forTv()?->id === $this->tournament->id, 403);
        $url = null;
        if (! $stop) {
            $this->validate(['tvYoutube' => ['required', 'string', 'max:500']]);
            $url = TvMusic::embed(trim($this->tvYoutube));
            if (! $url) {
                $this->addError('tvYoutube', __('Bitte einen gültigen YouTube-Link zu einem Video oder einer Playlist einfügen.'));

                return;
            }
        }
        $this->tournament->forceFill(['tv_youtube_url' => $url, 'tv_music_revision' => (string) Str::uuid()])->save();
        session()->flash('tv-music-status', $stop ? __('Musik auf dem TV gestoppt.') : __('An den TV gesendet. Die Wiedergabe startet sofort bei bestehender Live-Verbindung.'));
    }

    public bool $hideNextRoundButton = false;

    public function mount(\App\Models\Tournament $tournament)
    {
        $this->tournament = $tournament;
    }

    public function refresh(): void
    {
        $this->tournament->refresh();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $this->tournament->loadMissing(['group', 'users.user', 'matches', 'rounds.matches.playerA.user', 'rounds.matches.playerB.user', 'rounds.matches.players.user']);

        return view('livewire.tournament')->title($this->tournament->name.' · Arcane Table');
    }

    public function openFinishModal(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        $this->modal('finish-tournament')->show();
    }

    public function finishTournament(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        $this->tournament->update(['status' => Status::CLOSED]);
        $this->modal('finish-tournament')->close();
    }

    public function drawUnsanctionedDecks(UnsanctionedDraw $draw): void
    {
        $this->updateDeckDraw(function ($state) use ($draw) {
            abort_if($state !== null, 422);

            return $draw->begin($this->tournament);
        });
    }

    public function drawNextColor(UnsanctionedDraw $draw): void
    {
        $this->updateDeckDraw(function ($state) use ($draw) {
            abort_if($state === null, 422);

            return $draw->next($state);
        });
    }

    public function startSecondColors(UnsanctionedDraw $draw): void
    {
        $this->updateDeckDraw(function ($state) use ($draw) {
            abort_if($state === null, 422);

            return $draw->beginSecond($state);
        });
    }

    public function redrawPlayerColor(int $player, int $slot, string $color, UnsanctionedDraw $draw): void
    {
        $this->updateDeckDraw(function ($state) use ($draw, $player, $slot, $color) {
            $this->checkDrawColor($state, $draw, $player, $slot, $color);
            abort_if(! auth()->user()?->is_admin && ($state['kept'][$player][$slot] ?? false), 422);

            return $draw->redraw($state, $player);
        }, $player);
    }

    public function keepMyDeckColor(int $slot, string $color, UnsanctionedDraw $draw): void
    {
        $player = $this->tournament->participant()?->id;
        abort_if($player === null, 403);
        $this->updateDeckDraw(function ($state) use ($draw, $player, $slot, $color) {
            $this->checkDrawColor($state, $draw, $player, $slot, $color);
            $state['kept'][$player][$slot] = true;

            return $state;
        }, $player);
    }

    private function checkDrawColor(?array $state, UnsanctionedDraw $draw, int $player, int $slot, string $color): void
    {
        if ($state === null || $draw->redrawSlot($state, $player) !== $slot || $state['colors'][$player][$slot] !== $color) {
            throw ValidationException::withMessages([
                'deckDraw' => __('Diese Farbe wurde inzwischen aktualisiert. Prüfe die aktuelle Zuteilung.'),
            ]);
        }
    }

    private function updateDeckDraw(callable $change, ?int $player = null): void
    {
        DB::transaction(function () use ($change, $player) {
            $this->tournament = $this->tournament->newQuery()->lockForUpdate()->findOrFail($this->tournament->id);
            abort_unless(auth()->user()?->is_admin || ($player !== null && $this->tournament->participant()?->id === $player), 403);
            abort_unless($this->tournament->format === 'unsanctioned' && $this->tournament->status === Status::OPEN, 422);
            $this->tournament->update(['unsanctioned_draw' => $change($this->tournament->unsanctioned_draw)]);
        });
    }

    public function startNextRound(SwissTournamentService $swissTournamentService, CommanderTournamentService $commanderService, ?string $drawRevision = null): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        DB::transaction(function () use ($swissTournamentService, $commanderService, $drawRevision) {
            $this->tournament = $this->tournament->newQuery()->lockForUpdate()->findOrFail($this->tournament->id);
            abort_if($this->tournament->status === Status::CLOSED, 422);
            abort_if($this->tournament->currentRound() && ! $this->tournament->currentRound()->isCompleted(), 422);
            abort_if($this->tournament->users()->count() < 2, 422);
            if ($this->tournament->format === 'commander') {
                abort_if($this->tournament->rounds()->count() >= $this->tournament->round_limit, 422);
            }
            if ($this->tournament->format === 'unsanctioned') {
                abort_if($this->tournament->allMatchesGenerated(), 422);
                $assigned = array_keys($this->tournament->unsanctioned_draw['assignments'] ?? []);
                if ($this->tournament->users()->pluck('id')->sort()->values()->all() !== collect($assigned)->sort()->values()->all()) {
                    throw ValidationException::withMessages(['deckDraw' => __('Lose die Decks für alle Teilnehmenden aus, bevor du die Runde startest.')]);
                }
                if ($this->tournament->status === Status::OPEN && $drawRevision !== $this->tournament->unsanctioned_draw['revision']) {
                    throw ValidationException::withMessages(['deckDraw' => __('Die Auslosung wurde aktualisiert. Prüfe die Decks und starte die Runde erneut.')]);
                }
            }
            $service = $this->tournament->format === 'commander' ? $commanderService : $swissTournamentService;
            if (! $service->generateNextRound($this->tournament)) {
                $this->modal('no-more-matches')->show();
                $this->hideNextRoundButton = true;

                return;
            }
            $this->tournament->update(['status' => Status::IN_PROGRESS]);
            $this->tournament->refresh();
        });
    }

    private function reportingTable(int $matchId): RoundMatch
    {
        $this->tournament->refresh();
        abort_unless($this->tournament->format === 'commander' && $this->tournament->status === Status::IN_PROGRESS, 422);
        $match = $this->tournament->currentRound()?->matches()->with('players')->find($matchId);
        abort_unless($match, 404);
        $participant = $this->tournament->participant();
        abort_unless(auth()->user()?->is_admin || ($participant && $match->players->contains('id', $participant->id)), 403);

        return $match;
    }

    private function saveCommanderScores(RoundMatch $match, array $scores): void
    {
        abort_unless($match->newQuery()->whereKey($match->id)->whereNull('commander_scores')->whereNull('result')
            ->update(['commander_scores' => json_encode($scores, JSON_THROW_ON_ERROR), 'life_revision' => DB::raw('life_revision + 1')]), 409);
        $this->tournament->refresh();
    }

    public function reportCommanderWinner(int $matchId, int $winnerId): void
    {
        $match = $this->reportingTable($matchId);
        abort_unless($match->players->contains('id', $winnerId), 422);
        $this->saveCommanderScores($match, $match->players->mapWithKeys(fn ($player) => [$player->id => $player->id === $winnerId ? 3 : 0])->all());
    }

    public function reportCommanderTimeout(int $matchId, array $survivors): void
    {
        $match = $this->reportingTable($matchId);
        abort_unless($match->timer_ends_at?->isPast(), 422);
        validator(['survivors' => $survivors], [
            'survivors' => ['required', 'array', 'min:1', 'max:5'],
            'survivors.*' => ['required', 'integer', 'distinct', Rule::in($match->players->modelKeys())],
        ])->validate();
        $survivors = array_map('intval', $survivors);
        $this->saveCommanderScores($match, $match->players->mapWithKeys(fn ($player) => [$player->id => in_array($player->id, $survivors, true) ? 1 : 0])->all());
    }

    public function reportCommanderDraw(int $matchId): void
    {
        $match = $this->reportingTable($matchId);
        $this->saveCommanderScores($match, $match->players->mapWithKeys(fn ($player) => [$player->id => 1])->all());
    }

    public function updateCurrentMatchForUser(RoundMatchResult $result): void
    {
        $this->tournament->refresh();
        abort_unless($this->tournament->status === Status::IN_PROGRESS, 422);
        abort_if($this->tournament->format === 'commander', 422);
        $match = $this->tournament->currentRound()?->getMatchForUser();
        abort_unless($match && $match->player_b_id, 403);
        // Only the first submission wins, even if both players submit together.
        abort_unless($match->newQuery()->whereKey($match->id)->whereNull('result')->update([
            'result' => $result->value,
            'game_wins' => $result === RoundMatchResult::DRAW ? null : json_encode(array_combine([$match->player_a_id, $match->player_b_id], array_map('intval', explode('-', $result->value))), JSON_THROW_ON_ERROR),
            'life_revision' => DB::raw('life_revision + 1'),
        ]), 409);
        $this->tournament->refresh();

    }
}
