<?php

namespace App\Chrono;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ContractPreviewInput
{
    private function __construct(
        public string $month,
        public DateTimeImmutable $employedFrom,
        public ?DateTimeImmutable $employedThrough,
        public int $openingMinutes,
    ) {}

    public static function from(array $input): self
    {
        $month = $input['month'] ?? null;
        $opening = $input['opening'] ?? null;
        if (!is_string($month) || !preg_match('/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/', $month)
            || !is_string($opening) || !preg_match('/\A([+-]?)([0-9]{1,6}):([0-5][0-9])\z/', $opening, $parts)) {
            throw new InvalidArgumentException('Invalid preview month or opening balance.');
        }
        $from = self::date($input['employed_from'] ?? null);
        $rawThrough = $input['employed_through'] ?? null;
        $through = $rawThrough === null || $rawThrough === '' ? null : self::date($rawThrough);
        if ($through !== null && $through < $from) {
            throw new InvalidArgumentException('Employment dates are reversed.');
        }
        $minutes = (int) $parts[2] * 60 + (int) $parts[3];
        return new self($month, $from, $through, $parts[1] === '-' ? -$minutes : $minutes);
    }

    public static function date(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Invalid Berlin calendar date.');
        }
        return new DateTimeImmutable($value, new DateTimeZone('Europe/Berlin'));
    }
}
