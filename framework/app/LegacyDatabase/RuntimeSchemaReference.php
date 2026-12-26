<?php

namespace App\LegacyDatabase;

use RuntimeException;
use WeakMap;

/**
 * Reuse only the anonymous, read-only reference, never a live connection,
 * user, admission result, or observation of the application's database.
 */
final class RuntimeSchemaReference
{
    /** @var WeakMap<RuntimeAdmission, self> */
    private static WeakMap $references;

    private function __construct(
        private readonly string $source,
        private readonly VacationWorkflowV7References|VacationPlanningV8References $reference,
    ) {}

    public static function forAdmission(RuntimeAdmission $admission): VacationWorkflowV7References|VacationPlanningV8References
    {
        $source = file_get_contents(dirname(__DIR__, 3).'/docs/framework/schema-map.json');
        if ($source === false) {
            throw new RuntimeException('Canonical schema mapping required.');
        }

        self::$references ??= new WeakMap;
        $entry = self::$references[$admission] ?? null;
        if ($entry === null || $entry->source !== $source) {
            $mapping = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
            $reference = VacationWorkflowV7References::forAdmission($mapping, $admission);
            $entry = self::$references[$admission] = new self($source, $reference);
        }

        return $entry->reference;
    }
}
