<?php

namespace App\View\ExistingUi;

/** Already-authorized audit values and display labels. */
final readonly class HistoryPage
{
    /**
     * @param list<array{id: int, occurred_at: string, entity: string, record_id: int,
     *     operation: string, actor: string, reason: string,
     *     presentation: array{rows: list<array{field: string, before: string, after: string}>,
     *         before: string, after: string, limited: bool, available: bool}, relation?: ?array}>
     *     $entries Unescaped selected display values, in the reader's order; no raw snapshots.
     * @param array<string, string> $values Native trimmed filter form values.
     * @param list<string> $errors Native filter errors, not exception details.
     * @param array<string, string> $entities Native entity labels.
     * @param ?string $newestUrl Same filters without the cursor, when paging.
     * @param ?string $olderUrl Last returned row ID, only for exactly 100 rows.
     * @param ?string $exportUrl Same existing filters and current cursor, selected page only.
     * @param ?string $correlatedExportUrl Explicit bounded references, not implicit filter expansion.
     * @param bool $showRelations Explicit HTML opt-in, preserved by filter/paging controls.
     * @param ?array $relations Existing validated public collections only, enriched with fixed display labels.
     * @param ?string $relationsUrl Same filters/cursor with only the display opt-in toggled.
     * @param array<string, string> $operations Canonical audit-operation labels, not booking actions.
     */
    public function __construct(
        public array $entries,
        public array $values,
        public array $errors,
        public array $entities,
        public ?string $newestUrl = null,
        public ?string $olderUrl = null,
        public ?string $exportUrl = null,
        public ?string $correlatedExportUrl = null,
        public bool $showRelations = false,
        /** Public validated correlation collections only; no internal owners/raw snapshots. */
        public ?array $relations = null,
        public ?string $relationsUrl = null,
        public array $operations = [],
    ) {}

    public static function actorLabel(string $actor, int $viewer, string $name): string
    {
        if (preg_match('/\A(web|api):([1-9][0-9]*)(?::user:\2)?\z/', $actor, $match)) {
            $person = $match[2] === (string) $viewer ? $name : 'Konto #'.$match[2];
            return $match[1] === 'api' ? $person.' · API' : $person;
        }
        if (preg_match('/\Aterminal:([1-9][0-9]*):user:([1-9][0-9]*)\z/', $actor, $match)) {
            $person = $match[2] === (string) $viewer ? $name : 'Konto #'.$match[2];
            return $person.' · Praxisterminal #'.$match[1];
        }
        return $actor;
    }

    public static function comparisonValue(string $field, string $value): string
    {
        if ($value === 'null') {
            return '—';
        }

        if (str_ends_with($field, ' (Unixsekunden)')) {
            $epoch = json_decode($value);
            if (is_int($epoch) && $epoch > 0) {
                $date = gmdate('Y-m-d\TH:i:s\Z', $epoch);
                $formatted = HumanTime::full($date, includeSeconds: true);
                return $formatted !== $date ? $formatted : $value;
            }
            return $value;
        }

        $labels = explode(' / ', $field);
        if (in_array(end($labels), ['Beginn', 'Ende', 'Datum', 'Gültig ab'], true)) {
            $date = json_decode($value);
            if (is_string($date) && ($formatted = HumanTime::full($date, includeSeconds: true)) !== $date) {
                return $formatted;
            }
        }

        return $value;
    }
}
