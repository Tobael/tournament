<?php

namespace App\Services;

use App\Models\Tournament;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JumpstartDraw
{
    public const PAIRS = ['WU', 'WB', 'WR', 'WG', 'UB', 'UR', 'UG', 'BR', 'BG', 'RG'];

    public static function color(string $color): string
    {
        return match ($color) {
            'W' => __('Weiß'), 'U' => __('Blau'), 'B' => __('Schwarz'), 'R' => __('Rot'), 'G' => __('Grün'),
        };
    }

    public static function label(string $pair): string
    {
        return implode(' / ', array_map(self::color(...), str_split($pair)));
    }

    public function begin(Tournament $tournament): array
    {
        $players = $tournament->users()->pluck('id')->shuffle()->all();
        $available = array_diff(self::PAIRS, [$tournament->unsanctioned_unused_pair]);
        $plan = count($players) >= 2 ? $this->plan(array_fill_keys($players, []), $available, $tournament->unsanctioned_boxes) : null;

        if ($plan === null) {
            throw ValidationException::withMessages([
                'deckDraw' => __('Für diese Auslosung werden mindestens zwei Teilnehmende und genug Boxen für unterschiedliche Farbpaare benötigt.'),
            ]);
        }

        return $this->next([
            'players' => $players,
            'pairs' => array_values($available),
            'boxes' => $tournament->unsanctioned_boxes,
            'plan' => $plan,
            'colors' => [],
            'used' => [],
            'stage' => 'first',
        ]);
    }

    public function next(array $draw): array
    {
        abort_unless(in_array($draw['stage'], ['first', 'second'], true), 422);
        if (isset($draw['pending'])) {
            throw ValidationException::withMessages([
                'deckDraw' => __('Die aktuelle Person muss zuerst ihre Farbe akzeptieren oder neu mischen.'),
            ]);
        }
        $slot = $draw['stage'] === 'first' ? 0 : 1;
        $player = array_find($draw['players'], fn ($id) => ! isset($draw['colors'][$id][$slot]));
        abort_if($player === null, 422);
        $draw['pending'] = ['player' => $player, 'slot' => $slot];

        return $this->reveal($draw, $player, $slot);
    }

    public function beginSecond(array $draw): array
    {
        abort_unless($draw['stage'] === 'review', 422);
        $draw['stage'] = 'second';

        return $this->next($draw);
    }

    public function pendingSlot(array $draw, int $player): ?int
    {
        return ($draw['pending']['player'] ?? null) === $player ? $draw['pending']['slot'] : null;
    }

    public function hasRedrawn(array $draw, int $player): bool
    {
        return count($draw['used'][$player] ?? []) > count($draw['colors'][$player] ?? []);
    }

    public function redrawPlan(array $draw, int $player): ?array
    {
        $slot = $this->pendingSlot($draw, $player);
        if ($slot === null || $this->hasRedrawn($draw, $player)) {
            return null;
        }

        $fixed = array_replace(array_fill_keys($draw['players'], []), $draw['colors']);
        unset($fixed[$player][$slot]);

        return $this->plan($fixed, $draw['pairs'], $draw['boxes'], $draw['used']);
    }

    public function accept(array $draw, int $player): array
    {
        $slot = $this->pendingSlot($draw, $player);
        abort_if($slot === null, 422);
        unset($draw['pending']);

        if (! array_any($draw['players'], fn ($id) => ! isset($draw['colors'][$id][$slot]))) {
            $draw['stage'] = $slot === 0 ? 'review' : 'complete';
        }

        return $this->packCompleted($draw);
    }

    public function redraw(array $draw, int $player): array
    {
        $plan = $this->redrawPlan($draw, $player);
        if ($plan === null) {
            throw ValidationException::withMessages([
                'deckDraw' => $this->hasRedrawn($draw, $player)
                    ? __('Du hast bereits einmal neu gemischt.')
                    : __('Für diese Person ist keine neue Farbe verfügbar, die zu allen übrigen Zuteilungen passt.'),
            ]);
        }
        $draw['plan'] = $plan;

        return $this->accept($this->reveal($draw, $player, $this->pendingSlot($draw, $player)), $player);
    }

    private function reveal(array $draw, int $player, int $slot): array
    {
        $color = $draw['plan'][$player][$slot];
        $draw['colors'][$player][$slot] = $color;
        $draw['used'][$player][] = $color;
        $draw['revision'] = (string) Str::uuid();
        $draw['revealed_at'] = now()->getTimestampMs();
        $draw['reveals'][] = [
            'revision' => $draw['revision'],
            'time' => $draw['revealed_at'],
            'player' => $player,
            'slot' => $slot,
            'color' => $color,
        ];
        $draw['reveals'] = array_slice($draw['reveals'], -30);

        return $draw;
    }

    private function packCompleted(array $draw): array
    {
        if ($draw['stage'] !== 'complete') {
            return $draw;
        }
        $pairs = array_map($this->canonicalPair(...), $draw['colors']);
        $packing = $this->pack(array_values($pairs), $draw['boxes']);
        foreach ($pairs as $player => $pair) {
            $draw['assignments'][$player] = [
                'pair' => implode($draw['colors'][$player]),
                'boxes' => $packing[$pair],
            ];
        }

        return $draw;
    }

    private function canonicalPair(array $colors): string
    {
        return implode(array_intersect(str_split('WUBRG'), $colors));
    }

    private function plan(array $fixed, array $pairs, int $boxCount, array $used = []): ?array
    {
        if (count($fixed) > count($pairs) || 2 * count($fixed) > 5 * $boxCount) {
            return null;
        }
        $options = [];
        foreach ($fixed as $player => $colors) {
            $options[$player] = [];
            foreach ($pairs as $pair) {
                $bits = 1 << array_search($pair, self::PAIRS, true);
                foreach ([str_split($pair), str_split(strrev($pair))] as $ordered) {
                    $previous = $used[$player] ?? [];
                    if (($colors[0] ?? $ordered[0]) === $ordered[0] && ($colors[1] ?? $ordered[1]) === $ordered[1]
                        && (isset($colors[0]) || ! in_array($ordered[0], $previous, true))
                        && (isset($colors[1]) || ! in_array($ordered[1], $previous, true))) {
                        $options[$player][] = [$bits, $ordered];
                    }
                }
            }
            shuffle($options[$player]);
        }
        uasort($options, fn ($a, $b) => count($a) <=> count($b));
        $failed = [];

        return $this->solve($options, $boxCount, $failed);
    }

    private function solve(array $options, int $boxCount, array &$failed, int $mask = 0, array $usage = []): ?array
    {
        if (! $options) {
            return [];
        }
        // A mask determines the inventory consumed and the number of players already assigned.
        if (isset($failed[$mask])) {
            return null;
        }

        $player = array_key_first($options);
        $choices = $options[$player];
        unset($options[$player]);
        foreach ($choices as [$bit, $colors]) {
            if ($mask & $bit) {
                continue;
            }
            [$first, $second] = $colors;
            $next = $usage;
            $next[$first] = ($next[$first] ?? 0) + 1;
            $next[$second] = ($next[$second] ?? 0) + 1;
            if (max($next[$first], $next[$second]) <= $boxCount) {
                $result = $this->solve($options, $boxCount, $failed, $mask | $bit, $next);
                if ($result !== null) {
                    return [$player => $colors] + $result;
                }
            }
        }
        $failed[$mask] = true;

        return null;
    }

    private function pack(array $pairs, int $boxCount): array
    {
        $boxes = array_fill(1, $boxCount, array_fill_keys(str_split('WUBRG'), true));
        $packing = [];
        $groups = $this->pairDecks($pairs, $boxCount);
        foreach ($groups as $index => $group) {
            foreach ($group as $pair) {
                foreach (str_split($pair) as $color) {
                    $boxes[$index + 1][$color] = false;
                    $packing[$pair][$color] = $index + 1;
                }
            }
        }

        // Fill remaining decks from the unused copies of each color.
        foreach (array_diff($pairs, array_keys($packing)) as $pair) {
            $colors = str_split($pair);
            $sharedBox = array_find_key($boxes, fn ($box) => $box[$colors[0]] && $box[$colors[1]]);
            foreach ($colors as $color) {
                $box = $sharedBox ?? array_find_key($boxes, fn ($box) => $box[$color]);
                $boxes[$box][$color] = false;
                $packing[$pair][$color] = $box;
            }
        }

        return $packing;
    }

    private function pairDecks(array $pairs, int $limit): array
    {
        if (count($pairs) < 2 || $limit === 0) {
            return [];
        }

        $first = array_shift($pairs);
        $best = $this->pairDecks($pairs, $limit);
        foreach ($pairs as $index => $second) {
            if (strpbrk($first, $second) === false) {
                $groups = [[$first, $second], ...$this->pairDecks(array_diff_key($pairs, [$index => true]), $limit - 1)];
                if (count($groups) > count($best)) {
                    $best = $groups;
                }
            }
        }

        return $best;
    }
}
