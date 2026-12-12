<?php

namespace App\View\ExistingUi;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Applies to already authorized rows, after review classification and before paging. */
final readonly class TimeRecordFilter
{
    public const KINDS = ['work' => 'Arbeitszeit', 'absence' => 'Abwesenheit', 'open' => 'Laufend'];

    private function __construct(
        public string $search,
        public string $kind,
        public ?string $from,
        public ?string $to,
    ) {}

    public static function fromRequest(array $query, string $search, DateTimeImmutable $now): self
    {
        $kind = $query['kind'] ?? '';
        if (($kind !== '' && (!is_string($kind) || !isset(self::KINDS[$kind])))
            || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search, 'UTF-8') > 100
            || preg_match('/[\x00-\x1f\x7f]/', $search)) {
            throw new InvalidArgumentException('Ungültiger Buchungsfilter.');
        }

        $today = $now->setTimezone(new DateTimeZone('Europe/Berlin'));
        [$from, $to] = match ($query['period'] ?? '') {
            '' => [null, null],
            'today' => [$today, $today],
            'week' => [$today->modify('monday this week'), $today->modify('sunday this week')],
            'month' => [$today->modify('first day of this month'), $today->modify('last day of this month')],
            'previous' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            'custom' => [self::date($query['from'] ?? null), self::date($query['to'] ?? null)],
            default => throw new InvalidArgumentException('Ungültiger Zeitraum.'),
        };
        if ($from > $to) {
            throw new InvalidArgumentException('Das Ende liegt vor dem Beginn.');
        }

        return new self(trim($search), $kind, $from?->format('Y-m-d'), $to?->format('Y-m-d'));
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
            && !str_starts_with($value, '0000-')) {
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Berlin'));
            if ($day && $day->format('Y-m-d') === $value) {
                return $day;
            }
        }
        throw new InvalidArgumentException('Bitte zwei gültige Daten auswählen.');
    }

    public function active(): bool
    {
        return $this->kind !== '' || $this->search !== '' || $this->from !== null;
    }

    public function select(array $rows, Copy $copy): array
    {
        if (!$this->active()) {
            return $rows;
        }
        $matches = [];
        foreach ($rows as $row) {
            if ($this->kind !== '' && (\booking_is_absence($row) !== ($this->kind === 'absence'))) {
                continue;
            }
            if ($this->kind === 'open' || $this->from !== null) {
                $span = \report_record_calculation($row);
                if ($this->kind === 'open' && $span['status'] !== 'open') {
                    continue;
                }
                if ($this->from !== null && ($span['day'] === null || $span['day'] < $this->from || $span['day'] > $this->to)) {
                    continue;
                }
            }
            if ($this->search !== '') {
                $fields = [$row['beschreibung'] ?? '', $row['absence_kind'] ?? '',
                    TimeRecordsPage::locationLabel($copy, $row['standort'] ?? null)];
                if (mb_stripos(implode("\n", $fields), $this->search, 0, 'UTF-8') === false) {
                    continue;
                }
            }
            $matches[] = $row;
        }
        return $matches;
    }
}
