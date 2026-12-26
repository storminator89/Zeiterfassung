<?php

namespace App\Http\Admin;

use App\Chrono\ChronoReads;
use App\Chrono\HolidayRefillPreviewReads;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final readonly class AdminHolidays
{
    public function __construct(
        private AdminAccess $access,
        private AdminPage $page,
        private ChronoReads $reads,
    ) {}

    /** Fetching and comparing never resolve a writer or submit calendar changes. */
    public function loadAutomaticHolidays(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        $request->session()->forget(['chrono_holiday_automatic','chrono_holiday_refill_receipt']);
        if (($form['load_holidays'] ?? null) !== '1' || !$this->reads instanceof HolidayRefillPreviewReads) {
            return $this->page->render($request, error: 'Feiertagsvorschau nicht verfügbar.')->setStatusCode(400);
        }
        try {
            $year=\App\Chrono\HolidayApiSource::year($form['holiday_year'] ?? null);
            $json=app(\App\Chrono\HolidayApiSource::class)->load($year);
            $preview=$this->reads->holidayRefillPreview($year,'BW',$json);
            $actor=$this->access->adminActor();
            $request->session()->put('chrono_holiday_automatic',[
                'actor'=>(int)$actor->getKey(), 'generation'=>$actor->auth_generation,
                'year'=>$year, 'json'=>$json, 'preview'=>$preview, 'token'=>bin2hex(random_bytes(32)), 'loaded_at'=>time(),
            ]);
            return (new RedirectResponse('admin.php?section=system#holiday-refill',303))->header('Cache-Control','no-store');
        } catch (AuthenticationException|AuthorizationException $error) { throw $error; }
        catch (InvalidArgumentException $error) { return $this->page->render($request,error:$error->getMessage(),holidayRefillDraft:['year'=>$year ?? ''])->setStatusCode(400); }
        catch (Throwable) { return $this->page->render($request,error:'Feiertage konnten nicht geladen werden. Bitte später erneut versuchen.',holidayRefillDraft:['year'=>$year ?? ''])->setStatusCode(503); }
    }

    /** The opaque form token selects only the public source already stored in this admin session. */
    public function importAutomaticHolidays(Request $request,#[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        $draft=HolidaySession::draft($request, $this->access->adminActor());
        if (($form['import_holidays'] ?? null)!=='1' || ($form['confirm_bw_source'] ?? null)!=='BW'
            || !is_string($form['holiday_import_token'] ?? null) || $draft===null
            || !hash_equals($draft['token'],$form['holiday_import_token'])) {
            return $this->page->render($request,error:'Bitte Feiertage erneut laden und die Übernahme bestätigen.')->setStatusCode(400);
        }
        // Never reuse a proposal after an uncertain write result; the original writer owns conflict/replay checks.
        $request->session()->forget('chrono_holiday_automatic');
        return $this->refillHolidays($request,[
            'refill_holidays'=>'1', 'holiday_year'=>$draft['year'], 'confirm_bw_source'=>'BW', 'holiday_json'=>$draft['json'],
        ]);
    }

    /** No page(), session/preferences/notices, form issuance, writer or persistent preview receipt. */
    public function previewHolidays(#[\SensitiveParameter] array $form): JsonResponse
    {
        $headers = ['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff'];
        if (($form['preview_holidays'] ?? null) !== '1' || !$this->reads instanceof HolidayRefillPreviewReads) {
            return new JsonResponse(['success'=>false,'message'=>'Ungültige Feiertagsprüfung.'],400,$headers);
        }
        try {
            $preview = $this->reads->holidayRefillPreview($form['holiday_year'] ?? null,
                $form['confirm_bw_source'] ?? null, $form['holiday_json'] ?? null);
            return new JsonResponse(['success'=>true,'data'=>$preview],200,$headers);
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException $error) {
            return new JsonResponse(['success'=>false,'message'=>$error->getMessage()],400,$headers);
        } catch (Throwable) {
            return new JsonResponse(['success'=>false,'message'=>'Feiertagsprüfung nicht verfügbar. Neu laden und Eingaben prüfen; nichts automatisch erneut senden.'],503,$headers);
        }
    }

    public function refillHolidays(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        // A new refused attempt must never display a previous successful receipt.
        $request->session()->forget('chrono_holiday_refill_receipt');
        require_once dirname(__DIR__, 4).'/lib/holiday_refill_draft.php';
        try {
            $receipt = $this->access->holidayRefill->apply(AdminForm::payload($form));
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException $error) {
            return $this->page->render($request, $error->getMessage(), holidayRefillDraft: \holiday_refill_rejected_draft($form))->setStatusCode(400);
        } catch (DomainException $error) {
            return $this->page->render($request, $error->getMessage(), holidayRefillDraft: \holiday_refill_rejected_draft($form))->setStatusCode(409);
        } catch (Throwable) {
            return AdminResponse::privateText('Feiertagsergänzung nicht bestätigt. Neu laden und gespeichertes Jahr prüfen; nicht automatisch wiederholen.', 503);
        }
        // Only after confirmed COMMIT. Fixed minimal receipt; no raw source or
        // old form/session state is retained and no automatic replay is offered.
        try {
            $actor = $this->access->user();
            $request->session()->flash('chrono_holiday_refill_receipt', ['actor' => (int) $actor->getAuthIdentifier(), 'result' => $receipt]);
        } catch (Throwable) {
            return AdminResponse::privateText('Feiertagsergänzung gespeichert. Gespeicherten Jahrgang prüfen; nicht erneut senden.', 200);
        }
        return (new RedirectResponse('admin.php?section=system#holiday-refill', 303))->header('Cache-Control', 'no-store');
    }
}
