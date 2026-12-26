<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\HolidayInventoryReads;
use App\Chrono\OwnAbsenceYearReads;
use App\Chrono\OwnCorrectionDecisionsReads;
use App\Chrono\OwnMonthReviewFindingReads;
use App\Chrono\OwnMonthReviewReads;
use App\Chrono\OwnOpenReviewReads;
use App\Chrono\OwnPeriodComparisonReads;
use App\Chrono\OwnSettingsProfileReads;
use PDO;

final readonly class PersonalQueries implements
    OwnOpenReviewReads,
    OwnCorrectionDecisionsReads,
    HolidayInventoryReads,
    OwnSettingsProfileReads,
    OwnMonthReviewReads,
    OwnMonthReviewFindingReads,
    OwnPeriodComparisonReads,
    OwnAbsenceYearReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function ownAbsenceYear(mixed $year = null, mixed $page = null): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($year, $page): array {
            require_once dirname(__DIR__, 4).'/lib/own_absence_year.php';

            return \chrono_own_absence_year_snapshot($pdo, (int) $actor->getKey(), $year, $page,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    public function ownPeriodComparison(string $from, string $through): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($from, $through): array {
            require_once dirname(__DIR__, 4).'/lib/own_period_comparison.php';

            return \own_period_comparison_snapshot($pdo, (int) $actor->getKey(), $from, $through,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    public function ownMonthReview(string $month): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($month): array {
            require_once dirname(__DIR__, 4).'/lib/own_month_review.php';

            return \chrono_own_month_review_snapshot($pdo, (int) $actor->getKey(), $month,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    /** Same own classifiers/counts and one bounded finding page share this fresh snapshot. */
    public function ownMonthReviewFindings(string $month,int $page): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($month,$page): array {
            require_once dirname(__DIR__, 4).'/lib/own_month_review.php';

            return \chrono_own_month_review_snapshot($pdo, (int) $actor->getKey(), $month,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')), $page);
        });
    }

    public function ownSettingsProfile(): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/own_settings_profile.php';

            return \own_settings_profile_snapshot($pdo, (int) $actor->getKey());
        });
    }

    /** Fixed own stored-row facts only, using the unchanged authorized snapshot. */
    public function ownOpenReview(): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/own_open_review.php';

            return chrono_own_open_review_snapshot($pdo, (int) $actor->getKey(),
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    /** Current own request outcomes only; metadata and current principal share one fresh snapshot. */
    public function ownCorrectionDecisions(): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/own_correction_decisions.php';

            return \chrono_own_correction_decisions_snapshot($pdo, (int) $actor->getKey(),
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    /** Existing stored yearly calendar inventory only; never import or attest completeness. */
    public function holidayInventory(mixed $requestedYear = null): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($requestedYear): array {
            require_once dirname(__DIR__, 4).'/lib/holiday_inventory.php';
            $year = holiday_inventory_year($requestedYear,
                (int) (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y'));

            return holiday_inventory($pdo, $year['year']) + ['selection_invalid' => $year['invalid']];
        });
    }
}
