<?php

namespace App\Vacation;

final class LeaveAccountSchema
{
    public static function tables(): array
    {
        return array_map(static fn (string $name): array => ['name' => $name, 'presence' => 'required', 'primary_key' => ['id']], [
            'vacation_account_activation', 'vacation_allowances', 'vacation_account_days',
        ]);
    }

    public static function createStatements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE vacation_account_activation(
 id INTEGER PRIMARY KEY CHECK(id=1),
 effective_on TEXT NOT NULL CHECK(length(effective_on)=10 AND date(effective_on,'+0 days') IS effective_on),
 actor_id INTEGER NOT NULL REFERENCES users(id),
 activated_at INTEGER NOT NULL CHECK(typeof(activated_at)='integer' AND activated_at>0),
 source_sha256 TEXT NOT NULL CHECK(length(source_sha256)=64 AND source_sha256 NOT GLOB '*[^0-9a-f]*')
)
SQL,
            <<<'SQL'
CREATE TABLE vacation_allowances(
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 user_id INTEGER NOT NULL REFERENCES users(id),
 year INTEGER NOT NULL CHECK(typeof(year)='integer' AND year BETWEEN 1900 AND 9999),
 kind TEXT NOT NULL CHECK(kind IN ('opening','entitlement','carry','adjustment')),
 days INTEGER NOT NULL CHECK(typeof(days)='integer' AND days BETWEEN -366 AND 366 AND (kind='adjustment' OR days>=0)),
 reason TEXT NOT NULL CHECK(length(CAST(reason AS BLOB)) BETWEEN 1 AND 1000 AND instr(reason,char(0))=0),
 actor_id INTEGER NOT NULL REFERENCES users(id),
 occurred_at INTEGER NOT NULL CHECK(typeof(occurred_at)='integer' AND occurred_at>0),
 command_id TEXT NOT NULL CHECK(length(command_id)=32 AND command_id NOT GLOB '*[^0-9a-f]*'),
 UNIQUE(actor_id,command_id)
)
SQL,
            <<<'SQL'
CREATE TABLE vacation_account_days(
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 user_id INTEGER NOT NULL REFERENCES users(id),
 day TEXT NOT NULL CHECK(length(day)=10 AND date(day,'+0 days') IS day),
 phase TEXT NOT NULL CHECK(phase IN ('reservation','approval','legacy')),
 request_id INTEGER REFERENCES vacation_requests(id),
 legacy_record_id INTEGER,
 CHECK((phase='legacy' AND request_id IS NULL AND legacy_record_id>0 AND legacy_record_id IS NOT NULL)
    OR (phase IN ('reservation','approval') AND request_id IS NOT NULL AND legacy_record_id IS NULL)),
 UNIQUE(request_id,phase,day), UNIQUE(legacy_record_id)
)
SQL,
            'CREATE INDEX vacation_allowances_account ON vacation_allowances(user_id,year,id)',
            "CREATE UNIQUE INDEX vacation_initial_allowance ON vacation_allowances(user_id,year,kind) WHERE kind IN ('opening','entitlement','carry')",
            'CREATE INDEX vacation_account_days_account ON vacation_account_days(user_id,day,phase,request_id)',
            "CREATE TRIGGER vacation_account_days_request BEFORE INSERT ON vacation_account_days WHEN NEW.request_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM vacation_requests WHERE id=NEW.request_id AND user_id=NEW.user_id AND NEW.day BETWEEN start_date AND end_date AND state IN ('pending','approved','cancel_pending')) BEGIN SELECT RAISE(ABORT,'Vacation account day must belong to its request'); END",
            ...self::immutable(),
        ];
    }

    private static function immutable(): array
    {
        $triggers = [];
        foreach (array_column(self::tables(), 'name') as $table) {
            foreach (['UPDATE', 'DELETE'] as $action) {
                $triggers[] = "CREATE TRIGGER immutable_{$table}_{$action} BEFORE $action ON $table BEGIN SELECT RAISE(ABORT,'Retain vacation account history'); END";
            }
        }
        return $triggers;
    }
}
