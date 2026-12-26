<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\ContractAccountTerms;
use App\Chrono\ContractBalanceEntries;
use App\Chrono\ContractPreviewInput;
use App\Chrono\ContractTimePreview;
use App\Chrono\OwnContractTimePreviewReads;
use Illuminate\Auth\Access\AuthorizationException;
use PDO;

final readonly class ContractQueries implements OwnContractTimePreviewReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function ownContractTimePreview(?ContractPreviewInput $input, bool $useOpening = false, ?string $accountMonth = null): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($input, $useOpening, $accountMonth): array {
            $balanceEnabled = att_one($pdo, 'SELECT version FROM app_migrations WHERE version=10') !== null;
            $id = (int) $actor->getKey();
            $terms = $useOpening ? ContractAccountTerms::current($pdo, $id) : null;
            $input = $terms === null ? $input : ContractPreviewInput::fromOpeningTerms($terms, $balanceEnabled ? $accountMonth : null);
            return self::contractPageActor($pdo, $actor) + [
                'balance_enabled' => $balanceEnabled,
                'month' => $input?->month,
                'opening_on' => $terms['opening_on'] ?? null,
                'preview' => $input === null ? null : ContractTimePreview::fromSnapshot($pdo, $id, $input,
                    new \DateTimeImmutable('now'), automatic: $balanceEnabled && $terms !== null),
            ];
        });
    }

    public function contractAccountPage(?int $target, int $historyPage, int $ledgerPage = 1): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($target, $historyPage, $ledgerPage): array {
            $id = (int) $actor->getKey();
            $admin = $actor->role === 'admin';
            $user = $target ?? $id;
            if (!$admin && $user !== $id) {
                throw new AuthorizationException;
            }
            $subject = att_one($pdo, 'SELECT id,username FROM users WHERE id=?', [$user]);
            if ($subject === null) {
                throw new \AttendanceError('Konto nicht verfügbar.', 404);
            }
            return self::contractPageActor($pdo, $actor) + [
                'subject' => $subject,
                'users' => $admin ? $pdo->query('SELECT id,username FROM users ORDER BY username,id')->fetchAll(PDO::FETCH_ASSOC) : [],
                'terms' => ContractAccountTerms::current($pdo, $user),
                'history' => ContractAccountTerms::history($pdo, $user, $historyPage),
                'ledger' => att_one($pdo, 'SELECT version FROM app_migrations WHERE version=10') === null
                    ? null : ContractBalanceEntries::history($pdo, $user, $ledgerPage),
            ];
        });
    }

    private static function contractPageActor(PDO $pdo, LegacyUser $actor): array
    {
        $id = (int) $actor->getKey();
        $status = attendance_status($pdo, $id);
        return [
            'id' => $id, 'username' => $actor->username, 'role' => $actor->role,
            'status' => [
                'success' => true,
                'expected_record' => $status['record_id'] === null ? null : (string) $status['record_id'],
            ] + $status,
        ];
    }
}
