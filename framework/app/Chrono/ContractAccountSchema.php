<?php

namespace App\Chrono;

/** Canonical additive schema for the contract account profile. */
final class ContractAccountSchema
{
    public const PROFILE = 'contract-account-v9';
    public const VERSIONS = [1, 2, 3, 4, 5, 7, 8, 9];

    public static function tables(): array
    {
        return [['name' => 'contract_account_terms', 'presence' => 'required', 'primary_key' => ['id']]];
    }

    public static function createStatements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE contract_account_terms(
 id INTEGER PRIMARY KEY CHECK(id>0),
 user_id INTEGER NOT NULL REFERENCES users(id) CHECK(user_id>0),
 revision INTEGER NOT NULL CHECK(revision>0),
 employed_from TEXT NOT NULL CHECK(length(employed_from)=10 AND employed_from>='1000-01-01' AND date(employed_from,'+0 days') IS employed_from),
 employed_through TEXT CHECK(employed_through IS NULL OR (length(employed_through)=10 AND date(employed_through,'+0 days') IS employed_through AND employed_through>=employed_from)),
 opening_on TEXT NOT NULL CHECK(length(opening_on)=10 AND date(opening_on,'+0 days') IS opening_on
     AND opening_on>=employed_from AND (employed_through IS NULL OR opening_on<=employed_through)),
 opening_minutes INTEGER NOT NULL CHECK(opening_minutes BETWEEN -59999999 AND 59999999),
 reason TEXT NOT NULL CHECK(length(CAST(reason AS BLOB)) BETWEEN 5 AND 1000),
 actor_id INTEGER NOT NULL REFERENCES users(id) CHECK(actor_id>0),
 occurred_at INTEGER NOT NULL CHECK(occurred_at>0),
 command_id TEXT NOT NULL UNIQUE CHECK(length(command_id)=32 AND command_id NOT GLOB '*[^0-9a-f]*'),
 UNIQUE(user_id,revision)
) STRICT
SQL,
            <<<'SQL'
CREATE TRIGGER contract_account_terms_insert BEFORE INSERT ON contract_account_terms
WHEN NEW.revision <> 1 + COALESCE((SELECT MAX(revision) FROM contract_account_terms WHERE user_id=NEW.user_id),0)
 OR NOT EXISTS(SELECT 1 FROM users WHERE id=NEW.user_id)
 OR NOT EXISTS(SELECT 1 FROM users WHERE id=NEW.actor_id AND role='admin' AND account_status='active')
 OR EXISTS(SELECT 1 FROM contract_account_terms WHERE command_id=NEW.command_id OR id=NEW.id)
BEGIN SELECT RAISE(ABORT,'Valid new contract account revision required'); END
SQL,
            "CREATE TRIGGER contract_account_terms_update BEFORE UPDATE ON contract_account_terms BEGIN SELECT RAISE(ABORT,'Retain original contract account revision'); END",
            "CREATE TRIGGER contract_account_terms_delete BEFORE DELETE ON contract_account_terms BEGIN SELECT RAISE(ABORT,'Retain original contract account revision'); END",
        ];
    }
}
