<?php

namespace App\Models;

use Database\Factories\TournamentUserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentUser extends Model
{
    /** @use HasFactory<TournamentUserFactory> */
    use HasFactory;

    protected $hidden = ['recovery_hash'];

    protected $fillable = [
        'tournament_id',
        'user_id',
    ];

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function points(): int
    {
        if ($this->tournament->format === 'commander') {
            return $this->tournament->matches->sum(fn (RoundMatch $match) => $match->commander_scores[$this->id] ?? 0);
        }

        return $this->tournament
            ->matches
            ->filter(fn (RoundMatch $match) => $match->player_a_id === $this->id || $match->player_b_id === $this->id)
            ->reduce(function (int $carry, RoundMatch $match) {
                $index = $match->player_a_id == $this->id ? 0 : 1;

                $points = $this->tournament->format === 'unsanctioned'
                    ? $match->result?->toMatchPoints()
                    : $match->result?->toPoints();

                return $carry + ($points[$index] ?? 0);
            }, 0);
    }

    public function games(): int
    {
        if ($this->tournament->format === 'commander') {
            return $this->tournament->matches->filter(fn (RoundMatch $match) => isset($match->commander_scores[$this->id]))->count();
        }

        return $this->tournament
            ->matches
            ->filter(fn (RoundMatch $match) => $match->player_a_id === $this->id || $match->player_b_id === $this->id)
            ->filter(fn (RoundMatch $match) => $match->result)
            ->count();
    }
}
