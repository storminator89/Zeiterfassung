<?php

namespace App\Http\Controllers;

use App\Chrono\ChronoReads;
use App\Chrono\ContractPreviewInput;
use App\Chrono\OwnContractTimePreviewReads;
use App\LegacyDatabase\RuntimeDatabase;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\Interactions;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final class LocalWebContractTimePreviewController extends Controller
{
    public function __construct(
        private ChronoReads $reads,
        private Interactions $interactions,
    ) {}

    public function __invoke(Request $request): Response
    {
        abort_unless($this->reads instanceof OwnContractTimePreviewReads, 404);
        $language = $request->session()->get('lang', 'de');
        $language = in_array($language, ['de', 'en', 'zh'], true) ? $language : 'de';
        $copy = require lang_path($language.'/contract-time-preview.php');
        $month = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m');
        $form = ['month' => $month, 'employed_from' => '', 'employed_through' => '', 'opening' => ''];
        $criteria = $error = null;
        $selectedAccountMonth = null;
        $balanceEnabled = app()->bound(RuntimeDatabase::class) && app(RuntimeDatabase::class)->isContractBalanceV10();
        $useOpening = false;
        $showManual = false;
        $status = 200;
        if ($request->isMethod('POST')) {
            $input = $request->request->all();
            unset($input['_token']);
            $showManual = ($input['use_opening'] ?? null) !== '1';
            foreach ($form as $key => $default) {
                $value = $input[$key] ?? null;
                $form[$key] = is_string($value) && strlen($value) <= 64 ? $value : $default;
            }
            try {
                if ($input === ['use_opening' => '1'] && app('router')->has('chrono.contract-account')) {
                    $useOpening = true;
                } elseif ($balanceEnabled && count($input) === 2 && ($input['use_opening'] ?? null) === '1') {
                    $selectedAccountMonth = ContractPreviewInput::month($input['month'] ?? null);
                    $useOpening = true;
                } elseif (array_diff_key($input, $form) !== []) {
                    throw new InvalidArgumentException('Unexpected preview field.');
                } else {
                    $criteria = ContractPreviewInput::from($input);
                }
            } catch (InvalidArgumentException) {
                $error = $copy['invalid'];
                $status = 400;
            }
        }
        $headers = ['Cache-Control' => 'no-store'];
        try {
            $snapshot = $this->reads->ownContractTimePreview($criteria, $useOpening, $selectedAccountMonth);
        } catch (AuthenticationException|AuthorizationException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            report($failure);
            return response($copy['unavailable'], 503, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        if ($useOpening && $snapshot['opening_on'] === null) {
            $error = $copy['terms_missing'];
            $status = 409;
        }

        return response()->view('chrono.contract-time-preview', [
            'page' => new AttendancePage(new Copy($language), $snapshot['id'], $snapshot['username'],
                $snapshot['role'], $snapshot['status'], interactions: $this->interactions, activePage: 'dashboard.php'),
            'form' => $form, 'copy' => $copy, 'preview' => $snapshot['preview'], 'previewError' => $error,
            'previewMonth' => $snapshot['month'], 'openingOn' => $snapshot['opening_on'],
            'balanceEnabled' => $snapshot['balance_enabled'],
            'accountMonth' => $useOpening ? ($snapshot['month'] ?? $selectedAccountMonth ?? $month) : $month,
            'showManual' => $showManual,
        ], $status, $headers);
    }
}
