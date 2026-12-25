<?php

declare(strict_types=1);

namespace CNA\Engine;

use InvalidArgumentException;

/**
 * Deterministic 64-bit seeded PRNG (xorshift128+ seeded via splitmix64).
 *
 * State is stored as two 64-bit signed PHP integers serialized as 16-char
 * unsigned hex strings so JSON serialization never loses precision.
 */
final class Rng
{
    private int $s0;
    private int $s1;
    private int $calls;

    private function __construct(int $s0, int $s1, int $calls = 0)
    {
        if ($s0 === 0 && $s1 === 0) {
            $s0 = self::hexToInt('9e3779b97f4a7c15');
            $s1 = self::hexToInt('bf58476d1ce4e5b9');
        }
        $this->s0 = $s0;
        $this->s1 = $s1;
        $this->calls = $calls;
    }

    public static function fromSeed(int $seed): self
    {
        $state = $seed;
        $s0 = self::splitmix64($state);
        $s1 = self::splitmix64($state);
        return new self($s0, $s1, 0);
    }

    /**
     * @param array{s0?: string|int, s1?: string|int, calls?: int} $data
     */
    public static function fromArray(array $data): self
    {
        $s0 = is_string($data['s0'] ?? null)
            ? self::hexToInt($data['s0'])
            : (int) ($data['s0'] ?? 0);
        $s1 = is_string($data['s1'] ?? null)
            ? self::hexToInt($data['s1'])
            : (int) ($data['s1'] ?? 0);
        $calls = (int) ($data['calls'] ?? 0);

        return new self($s0, $s1, $calls);
    }

    /**
     * @return array{s0: string, s1: string, calls: int}
     */
    public function toArray(): array
    {
        return [
            's0' => self::intToHex($this->s0),
            's1' => self::intToHex($this->s1),
            'calls' => $this->calls,
        ];
    }

    public function clone(): self
    {
        return new self($this->s0, $this->s1, $this->calls);
    }

    public function rollCount(): int
    {
        return $this->calls;
    }

    /**
     * Generates next deterministic 63-bit non-negative integer using xorshift128+.
     */
    public function nextU63(): int
    {
        $x = $this->s0;
        $y = $this->s1;
        $this->s0 = $y;
        $x ^= ($x << 23);
        $x ^= self::shr($x, 17);
        $x ^= $y ^ self::shr($y, 26);
        $this->s1 = $x;
        $this->calls++;

        $sum = self::add64($x, $y);
        return $sum & PHP_INT_MAX;
    }

    /**
     * Returns an integer uniformly distributed in [$min, $max] (inclusive).
     */
    public function nextInt(int $min, int $max): int
    {
        if ($min > $max) {
            throw new InvalidArgumentException("Invalid range: {$min}..{$max}");
        }
        if ($min === $max) {
            return $min;
        }
        $span = $max - $min + 1;
        // Rejection sampling to eliminate modulo bias.
        $limit = PHP_INT_MAX - (PHP_INT_MAX % $span);
        do {
            $val = $this->nextU63();
        } while ($val >= $limit);

        return $min + ($val % $span);
    }

    /**
     * Rolls a single six-sided die (1..6).
     */
    public function d6(): int
    {
        return $this->nextInt(1, 6);
    }

    /**
     * Rolls two six-sided dice and returns their sum (2..12).
     */
    public function twoD6(): int
    {
        return $this->d6() + $this->d6();
    }

    /**
     * Rolls two six-sided dice read sequentially (11..66, SPI 11.4).
     */
    public function d66(): int
    {
        return ($this->d6() * 10) + $this->d6();
    }

    /**
     * Rolls two six-sided dice once and returns both the sequential reading (11..66)
     * and the sum (2..12), as required by Close Assault (SPI 15.7).
     *
     * @return array{d1: int, d2: int, d66: int, sum: int}
     */
    public function d66WithSum(): array
    {
        $d1 = $this->d6();
        $d2 = $this->d6();
        return [
            'd1' => $d1,
            'd2' => $d2,
            'd66' => ($d1 * 10) + $d2,
            'sum' => $d1 + $d2,
        ];
    }

    /**
     * Logical (unsigned) right shift on 64-bit PHP integers.
     */
    private static function shr(int $value, int $bits): int
    {
        if ($bits <= 0) {
            return $value;
        }
        if ($bits >= 64) {
            return 0;
        }
        return ($value >> $bits) & ((1 << (64 - $bits)) - 1);
    }

    /**
     * Wrapping 64-bit two's-complement addition (avoids PHP int->float promotion on overflow).
     */
    private static function add64(int $a, int $b): int
    {
        $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);
        $hi = (self::shr($a, 32) + self::shr($b, 32) + ($lo >> 32)) & 0xFFFFFFFF;
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    /**
     * Wrapping 64-bit unsigned multiplication via 32-bit halves (exact, no float cast).
     */
    private static function mul64(int $a, int $b): int
    {
        $aLo = $a & 0xFFFFFFFF;
        $aHi = self::shr($a, 32);
        $bLo = $b & 0xFFFFFFFF;
        $bHi = self::shr($b, 32);

        // Split 32-bit low halves into 16-bit chunks so products never exceed 32 bits
        $a0 = $aLo & 0xFFFF;
        $a1 = $aLo >> 16;
        $b0 = $bLo & 0xFFFF;
        $b1 = $bLo >> 16;

        $p00 = $a0 * $b0;
        $p01 = $a0 * $b1;
        $p10 = $a1 * $b0;
        $p11 = $a1 * $b1;

        $mid = ($p00 >> 16) + ($p01 & 0xFFFF) + ($p10 & 0xFFFF);
        $lo = (($mid & 0xFFFF) << 16) | ($p00 & 0xFFFF);
        $carry = ($mid >> 16) + ($p01 >> 16) + ($p10 >> 16) + $p11;

        // Compute low 32 bits of (aHi * bLo + aLo * bHi) without exceeding signed 63-bit int range
        $aHi0 = $aHi & 0xFFFF;
        $aHi1 = $aHi >> 16;
        $bHi0 = $bHi & 0xFFFF;
        $bHi1 = $bHi >> 16;

        $crossLo = ($aHi0 * $b0) + ($a0 * $bHi0);
        $crossHi = ($aHi0 * $b1) + ($aHi1 * $b0) + ($a0 * $bHi1) + ($a1 * $bHi0);
        $hi = ($carry + $crossLo + (($crossHi & 0xFFFF) << 16)) & 0xFFFFFFFF;
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    private static function splitmix64(int &$state): int
    {
        $state = self::add64($state, self::hexToInt('9e3779b97f4a7c15'));
        $z = $state;
        $z = self::mul64($z ^ self::shr($z, 30), self::hexToInt('bf58476d1ce4e5b9'));
        $z = self::mul64($z ^ self::shr($z, 27), self::hexToInt('94d049bb133111eb'));
        return $z ^ self::shr($z, 31);
    }

    private static function intToHex(int $value): string
    {
        $hi = self::shr($value, 32);
        $lo = $value & 0xFFFFFFFF;
        return sprintf('%08x%08x', $hi, $lo);
    }

    private static function hexToInt(string $hex): int
    {
        $clean = strtolower(ltrim(trim($hex), '0x'));
        $clean = str_pad(substr($clean, -16), 16, '0', STR_PAD_LEFT);
        $hi = (int) hexdec(substr($clean, 0, 8));
        $lo = (int) hexdec(substr($clean, 8, 8));
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }
}
