<?php

declare(strict_types=1);

use App\LegacyDatabase\FreshLoginBudgetTable;

require_once dirname(__DIR__).'/framework/app/LegacyDatabase/FreshLoginBudgetTable.php';

function checkFreshBudget(PDO $db, bool $expected, string $test): void
{
    try {
        FreshLoginBudgetTable::requireEmpty($db);
        $accepted = true;
    } catch (RuntimeException) {
        $accepted = false;
    }
    if ($expected !== $accepted) {
        throw new RuntimeException("Unexpected admission for $test.");
    }
}

$db = new PDO('sqlite::memory:');
checkFreshBudget($db, false, 'missing table');
$db->exec('CREATE VIEW login_attempts AS SELECT 1 WHERE 0');
checkFreshBudget($db, false, 'empty view');
$db->exec('DROP VIEW login_attempts');
$db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY)');
checkFreshBudget($db, true, 'empty physical table');
$db->beginTransaction();
$db->exec('INSERT INTO login_attempts DEFAULT VALUES');
checkFreshBudget($db, false, 'occupied table inside the current transaction');
$db->rollBack();
checkFreshBudget($db, true, 'empty table after rollback');
$db->exec('DROP TABLE login_attempts');
checkFreshBudget($db, false, 'dropped table');
echo "PASS fresh login budget uses the current physical table and closes its cursors.\n";
