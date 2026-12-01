<?php

namespace App\Chrono;

/** Additive V10 ledger. Work bookings and opening terms keep their own history. */
final class ContractBalanceSchema
{
    public const PROFILE = 'contract-balance-v10';
    public const VERSIONS = [...ContractAccountSchema::VERSIONS, 10];

    public static function tables(): array
    {
        return [['name' => 'contract_balance_entries', 'presence' => 'required', 'primary_key' => ['id']]];
    }

    public static function createStatements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE contract_balance_entries(
 id INTEGER PRIMARY KEY CHECK(id>0),
 user_id INTEGER NOT NULL REFERENCES users(id) CHECK(user_id>0),
 terms_revision INTEGER NOT NULL CHECK(terms_revision>0),
 effective_on TEXT NOT NULL CHECK(length(effective_on)=10 AND effective_on>='1000-01-01' AND date(effective_on,'+0 days') IS effective_on),
 delta_minutes INTEGER NOT NULL CHECK(delta_minutes BETWEEN -59999999 AND 59999999 AND delta_minutes<>0),
 reason TEXT NOT NULL CHECK(length(CAST(reason AS BLOB)) BETWEEN 5 AND 1000),
 actor_id INTEGER NOT NULL REFERENCES users(id) CHECK(actor_id>0),
 occurred_at INTEGER NOT NULL CHECK(occurred_at>0),
 command_id TEXT NOT NULL UNIQUE CHECK(length(command_id)=32 AND command_id NOT GLOB '*[^0-9a-f]*'),
 FOREIGN KEY(user_id,terms_revision) REFERENCES contract_account_terms(user_id,revision)
) STRICT
SQL,
            'CREATE INDEX contract_balance_effective ON contract_balance_entries(user_id,effective_on,id)',
            <<<'SQL'
CREATE TRIGGER contract_balance_entries_insert BEFORE INSERT ON contract_balance_entries
WHEN NOT EXISTS(SELECT 1 FROM contract_account_terms t WHERE t.user_id=NEW.user_id
 AND t.revision=NEW.terms_revision AND t.revision=(SELECT MAX(revision) FROM contract_account_terms WHERE user_id=NEW.user_id)
 AND NEW.effective_on>=t.opening_on AND (t.employed_through IS NULL OR NEW.effective_on<=t.employed_through))
 OR NOT EXISTS(SELECT 1 FROM users WHERE id=NEW.actor_id AND role='admin' AND account_status='active')
 OR EXISTS(SELECT 1 FROM contract_balance_entries WHERE command_id=NEW.command_id OR id=NEW.id)
BEGIN SELECT RAISE(ABORT,'Valid new contract balance entry required'); END
SQL,
            "CREATE TRIGGER contract_balance_entries_update BEFORE UPDATE ON contract_balance_entries BEGIN SELECT RAISE(ABORT,'Retain original contract balance entry'); END",
            "CREATE TRIGGER contract_balance_entries_delete BEFORE DELETE ON contract_balance_entries BEGIN SELECT RAISE(ABORT,'Retain original contract balance entry'); END",
            <<<'SQL'
CREATE TRIGGER contract_account_terms_keep_balance BEFORE INSERT ON contract_account_terms
WHEN EXISTS(SELECT 1 FROM contract_balance_entries WHERE user_id=NEW.user_id
 AND (effective_on<NEW.opening_on OR effective_on>COALESCE(NEW.employed_through,'9999-12-31'))
 GROUP BY effective_on HAVING SUM(delta_minutes)<>0)
BEGIN SELECT RAISE(ABORT,'Keep effective balance entries within the contract dates'); END
SQL,
        ];
    }
}
