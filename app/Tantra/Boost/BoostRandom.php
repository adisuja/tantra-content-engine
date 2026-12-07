<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use Closure;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * tantra: the one source of chance for team boosts (planner and runner), so a
 * test can replay the same plan from a seed or pin every draw with a closure.
 */
final class BoostRandom
{
    /** @var Closure(int, int): int */
    private Closure $draw;

    /** @param (Closure(int, int): int)|null $draw */
    public function __construct(?Closure $draw = null)
    {
        $this->draw = $draw ?? fn (int $min, int $max): int => random_int($min, $max);
    }

    /** The same seed always gives the same sequence of draws. */
    public static function seeded(int $seed): self
    {
        $randomizer = new Randomizer(new Xoshiro256StarStar($seed));

        return new self(fn (int $min, int $max): int => $randomizer->getInt($min, $max));
    }

    /** A whole number in [$min, $max]. */
    public function int(int $min, int $max): int
    {
        return $max <= $min ? $min : ($this->draw)($min, $max);
    }

    /** A number strictly between 0 and 1. */
    public function unit(): float
    {
        return ($this->int(1, 1_000_000) - 0.5) / 1_000_000;
    }

    /** True about $percent times in a hundred. */
    public function chance(int $percent): bool
    {
        return $this->int(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T> the same items in a random order
     */
    public function shuffle(array $items): array
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->int(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }

        return $items;
    }
}
