<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\WorkModelCreditPreviewPageReads;
use App\Chrono\WorkModelCreditPreviewReads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use PDO;

final readonly class WorkModelQueries implements
    WorkModelCreditPreviewReads,
    WorkModelCreditPreviewPageReads
{
    public function __construct(private AuthorizedSnapshot $snapshot, private Factory $auth) {}

    public function workModels(): array
    {
        return $this->snapshot->web(fn (PDO $pdo, LegacyUser $actor): array =>
            ReadRows::all($pdo, 'SELECT m.*,u.username FROM work_models m JOIN users u ON u.id=m.user_id WHERE m.user_id=? OR CAST(? AS INTEGER)=1 ORDER BY m.valid_from DESC,m.id DESC LIMIT 200', [
                $actor->getKey(), (int) ($actor->role === 'admin'),
            ])
        );
    }

    public function workModelsPage(int $page = 1, ?int $selectedModelId = null): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($page, $selectedModelId): array {
            // Same queries and scope as native PR136; selection is read-only.
            // No caller-supplied owner/role and no list cap determines today's model.
            $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
            $scope = '(m.user_id=? OR CAST(? AS INTEGER)=1)';
            $parameters = [$actor->getKey(), (int) ($actor->role === 'admin')];
            $total = (int) ReadRows::all($pdo, 'SELECT COUNT(*) AS total FROM work_models m JOIN users u ON u.id=m.user_id WHERE '.$scope, $parameters)[0]['total'];
            $pageSize = 50;
            $pages = max(1, (int) ceil($total / $pageSize));
            $page = min(max(1, $page), $pages);
            $offset = ($page - 1) * $pageSize;
            $models = ReadRows::all($pdo, 'SELECT m.*,u.username,(SELECT e.id FROM work_models e WHERE e.user_id=m.user_id AND e.valid_from<=? ORDER BY e.valid_from DESC,e.id DESC LIMIT 1) AS effective_id FROM work_models m JOIN users u ON u.id=m.user_id WHERE '.$scope.' ORDER BY m.valid_from DESC,m.id DESC LIMIT '.$pageSize.' OFFSET '.$offset, array_merge([$today], $parameters));
            $selected = null;
            $selectionError = null;
            if ($selectedModelId !== null) {
                // Zero is the transport's explicit invalid-selection sentinel.
                if ($selectedModelId > 0) {
                    $selected = ReadRows::all($pdo, 'SELECT m.*,u.username FROM work_models m JOIN users u ON u.id=m.user_id WHERE '.$scope.' AND m.id=?', array_merge($parameters, [$selectedModelId]))[0] ?? null;
                }
                if ($selected === null) {
                    $selectionError = 'Modellversion nicht verfügbar. Bitte aus den sichtbaren Modellen neu auswählen.';
                }
            }
            $effective = null;
            if ($selectionError === null) {
                $owner = $selected === null ? $actor->getKey() : (int) $selected['user_id'];
                $effective = ReadRows::all($pdo, 'SELECT m.*,u.username FROM work_models m JOIN users u ON u.id=m.user_id WHERE '.$scope.' AND m.user_id=? AND m.valid_from<=? ORDER BY m.valid_from DESC,m.id DESC LIMIT 1', array_merge($parameters, [$owner, $today]))[0] ?? null;
            }

            return [
                'models' => $models, 'total' => $total, 'page' => $page, 'pages' => $pages, 'page_size' => $pageSize,
                'today' => $today, 'selected_model_id' => $selected === null ? 0 : (int) $selected['id'],
                'selected_model' => $selected, 'selection_error' => $selectionError, 'effective_model' => $effective,
            ];
        });
    }

    public function workModelTargets(): array
    {
        return $this->snapshot->admin('Nur die Verwaltung darf Arbeitszeitmodelle festlegen.', static function (PDO $pdo, LegacyUser $actor): array {
            return ReadRows::all($pdo, 'SELECT id,username FROM users ORDER BY username', []);
        });
    }

    /** Existing bounded Native hypothetical comparison; never a writer or recalculation. */
    public function workModelCreditPreview(array $command): array
    {
        return $this->workModelCreditPreviewSnapshot($command);
    }

    public function workModelCreditPreviewPage(array $command, mixed $page): array
    {
        return $this->workModelCreditPreviewSnapshot($command, true, $page);
    }

    private function workModelCreditPreviewSnapshot(array $command, bool $paged=false, mixed $page=null): array
    {
        $authenticated = $this->auth->guard()->user();
        if (! $authenticated instanceof LegacyUser || (int) $authenticated->getKey() < 1) {
            throw new AuthenticationException;
        }
        if ($authenticated->role !== 'admin') {
            throw new AuthorizationException('Nur die aktuelle Verwaltung darf Gutschriften vorab prüfen.');
        }
        $password = $authenticated->getAuthPassword();
        if (! is_string($password) || $password === '') {
            throw new AuthenticationException;
        }
        // Captured guard version, not a request value or a freshly invented
        // authority. The unchanged snapshot still verifies source/generation.
        $version = hash('sha256', $password);
        $actorId = (int) $authenticated->getKey();
        unset($password);

        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($command, $version, $actorId, $paged, $page): array {
            if ((int) $actor->getKey() !== $actorId || $actor->role !== 'admin') {
                throw new AuthorizationException('Nur die aktuelle Verwaltung darf Gutschriften vorab prüfen.');
            }
            require_once dirname(__DIR__, 4).'/lib/work_model_credit_preview.php';

            return $paged?work_model_credit_preview_locked($pdo, $actorId, $version, $command, $page)
                :work_model_credit_preview_locked($pdo, $actorId, $version, $command);
        });
    }
}
