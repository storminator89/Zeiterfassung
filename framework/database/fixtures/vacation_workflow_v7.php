<?php

use App\Vacation\VacationSchema;
use App\LegacyDatabase\MemoryOnly;
use App\LegacyDatabase\SchemaLineage;

// Anonymous canonical reference only; no file, account, credentials or activation.
return static function (PDO $pdo, array|SchemaLineage $mapping): void {
    MemoryOnly::connection($pdo);
    $lineage = SchemaLineage::from($mapping);
    $build = require __DIR__.'/account_lifecycle_v5.php';
    $build($pdo, $lineage);
    $pdo->beginTransaction();
    try {
        VacationSchema::initializeFreshLocked($pdo, $lineage);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
};
