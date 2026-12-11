<?php

namespace App\Http\Controllers;

use App\Enums\Status;
use App\Models\Tournament;

class TournamentTvController extends Controller
{
    public function latest()
    {
        $tournament = Tournament::forTv();

        return response()->view('tournament-tv', [
            ...($tournament ? $this->board($tournament) : ['tournament' => null]),
            'automatic' => true,
            'tvChoices' => $this->choices($tournament),
        ])->header('Cache-Control', 'no-store');
    }

    public function latestState()
    {
        return $this->stateResponse(Tournament::forTv());
    }

    private function board(Tournament $tournament): array
    {
        $tournament->load(['group', 'users.user', 'matches', 'rounds.matches.playerA.user', 'rounds.matches.playerB.user', 'rounds.matches.players.user']);

        return [
            'tournament' => $tournament,
            'standings' => $tournament->standings(),
            'currentRound' => $tournament->currentRound(),
        ];
    }

    public function show(Tournament $tournament)
    {
        return response()->view('tournament-tv', [
            ...$this->board($tournament),
            'tvChoices' => $this->choices($tournament),
        ])->header('Cache-Control', 'no-store');
    }

    public function state(Tournament $tournament)
    {
        return $this->stateResponse($tournament);
    }

    private function choices(?Tournament $visible): array
    {
        $choices = [[
            'url' => route('tv'),
            'stateUrl' => route('tv.state'),
            'label' => __('Automatisch'),
            'automatic' => true,
        ]];

        $events = Tournament::query()->latest()->orderByDesc('id');
        if (! auth()->user()?->is_admin) {
            // Invitation links remain usable as shareable bookmarks without listing other events.
            $watched = session('tv.watched_tournaments', []);
            if ($visible && ! in_array($visible->id, $watched, true)) {
                $watched = [...array_slice($watched, -19), $visible->id];
                session(['tv.watched_tournaments' => $watched]);
            }
            $events->whereKey($watched);
        }

        foreach ($events->get(['id', 'name', 'invite_token', 'status', 'scheduled_on']) as $event) {
            $status = match ($event->status) {
                Status::OPEN => __('Anmeldung offen'),
                Status::IN_PROGRESS => __('Wird gespielt'),
                Status::CLOSED => __('Beendet'),
            };
            $date = $event->scheduled_on?->format('d.m.Y');
            $choices[] = [
                'url' => route('play.tv', $event->invite_token),
                'stateUrl' => route('play.tv.state', $event->invite_token),
                'label' => implode(' · ', array_filter([$event->name, $date, $status])),
                'automatic' => false,
            ];
        }

        return $choices;
    }

    private function stateResponse(?Tournament $tournament)
    {
        return response()->json([
            'html' => $tournament ? view('partials.tv-board', $this->board($tournament))->render() : view('partials.tv-empty')->render(),
            'invite' => $tournament?->invite_token,
            'closed' => $tournament?->status === Status::CLOSED,
            'title' => ($tournament?->name ?? 'Arcane Table').' · TV · Arcane Table',
            'playUrl' => $tournament ? route('play', $tournament->invite_token) : route('home', ['home' => 1]),
            'music' => ['url' => $tournament?->tv_youtube_url, 'revision' => $tournament?->tv_music_revision],
            'choices' => $this->choices($tournament),
            'serverTime' => now()->getTimestampMs(),
        ])->header('Cache-Control', 'no-store');
    }
}
