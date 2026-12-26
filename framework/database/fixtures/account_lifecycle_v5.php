<?php

use App\Accounts\AccountLifecycleSchema;
use App\LegacyDatabase\MemoryOnly;
use App\LegacyDatabase\SchemaLineage;

// NEW anonymous source only. No file, account, key, directory or runtime admission.
return static function (PDO $pdo, array|SchemaLineage $mapping): void {
    MemoryOnly::connection($pdo);
    $lineage = SchemaLineage::from($mapping);
    $build = require __DIR__.'/intake_policy_v4.php';
    $build($pdo, $lineage->mapping);
    $pdo->beginTransaction();
    try {
        AccountLifecycleSchema::initializeFreshLocked($pdo, $lineage);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
};
