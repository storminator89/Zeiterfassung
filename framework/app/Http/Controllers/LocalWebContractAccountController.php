<?php

namespace App\Http\Controllers;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\LegacyUser;
use App\Chrono\ChronoReads;
use App\Chrono\ContractAccountTerms;
use App\Chrono\OwnContractTimePreviewReads;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\RuntimeDatabase;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\Interactions;
use AttendanceError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final class LocalWebContractAccountController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(
        private ChronoReads $reads,
        private Factory $auth,
        private AccountLifecycleWebIdentity $identity,
        private Interactions $interactions,
        private RuntimeDatabase $runtime,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($this->reads instanceof OwnContractTimePreviewReads, 404);
        [$language, $copy] = $this->copy($request);
        try {
            $target = $request->query('user_id');
            $target = $target === null ? null : ContractAccountTerms::identifier($target);
            $number = ContractAccountTerms::identifier($request->query('page', '1'));
            $ledgerNumber = ContractAccountTerms::identifier($request->query('ledger_page', '1'));
            if (max($number, $ledgerNumber) > 1000000) { throw new InvalidArgumentException; }
            $snapshot = $this->reads->contractAccountPage($target, $number, $ledgerNumber);
        } catch (AuthenticationException|AuthorizationException $failure) {
            throw $failure;
        } catch (AttendanceError $failure) {
            return $this->failure($copy['terms_missing'], $failure->status);
        } catch (InvalidArgumentException) {
            return $this->failure($copy['invalid_terms'], 400);
        } catch (Throwable $failure) {
            report($failure);
            return $this->failure($copy['unavailable'], 503);
        }
        return response()->view('chrono.contract-account', [
            'page' => new AttendancePage(new Copy($language), $snapshot['id'], $snapshot['username'],
                $snapshot['role'], $snapshot['status'], interactions: $this->interactions),
            'copy' => $copy, 'account' => $snapshot, 'historyPage' => $number, 'ledgerPage' => $ledgerNumber,
            'todayMonth' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m'),
        ], 200, self::HEADERS);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $actor = $this->auth->guard('web')->user();
        $authority = $actor instanceof LegacyUser ? $this->identity->capture($actor) : null;
        if ($authority === null) { throw new AuthenticationException; }
        if ($authority->role !== 'admin') { throw new AuthorizationException; }

        [, $copy] = $this->copy($request);
        $input = $request->request->all();
        unset($input['_token']);
        $adjust = ($input['action'] ?? null) === 'adjust_balance' && $this->runtime->isContractBalanceV10();
        try {
            $user = ContractAccountTerms::identifier($input['user_id'] ?? null);
            $writer = app(AttendanceWriter::class);
            if ($adjust) {
                unset($input['action']);
                $writer->postContractBalanceEntry($authority, $input);
            } else {
                $writer->changeContractAccount($authority, $input);
            }
            return new RedirectResponse('contract_account.php?user_id='.$user, 303, self::HEADERS);
        } catch (AuthenticationException|AuthorizationException $failure) {
            throw $failure;
        } catch (AttendanceError $failure) {
            $message = match ($failure->status) {
                409 => 'terms_conflict', 422 => 'balance_entries_outside', default => 'terms_missing',
            };
            return $this->failure($copy[$message], $failure->status);
        } catch (InvalidArgumentException) {
            return $this->failure($copy[$adjust ? 'invalid_balance_entry' : 'invalid_terms'], 400);
        } catch (Throwable $failure) {
            report($failure);
            return $this->failure($copy['terms_unconfirmed'], 503);
        }
    }

    private function copy(Request $request): array
    {
        $language = $request->session()->get('lang', 'de');
        $language = in_array($language, ['de', 'en', 'zh'], true) ? $language : 'de';
        return [$language, require lang_path($language.'/contract-time-preview.php')];
    }

    private function failure(string $message, int $status): Response
    {
        return response($message, $status, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
