<?php

namespace App\Http\Controllers;

use App\Chrono\ChronoReads;
use App\Vacation\LeaveAccount;
use App\Vacation\VacationCommand;
use App\Vacation\VacationWeb;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\Interactions;
use AttendanceError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class LocalWebLeaveAccountController extends Controller
{
    public function __construct(private VacationWeb $vacation,private ChronoReads $reads,
        private Factory $auth,private Interactions $interactions) {}

    public function index(Request $request)
    {
        return $this->render($request);
    }

    public function store(Request $request)
    {
        try {
            $input = $request->request->all();
            unset($input['_token']);
            $this->vacation->changeAccount($input);
            $query = $input['action']==='allowance' ? '?'.http_build_query(['year'=>$input['year'],'user'=>$input['user_id']]) : '';
            return new RedirectResponse('leave_account.php'.$query,303);
        } catch (AttendanceError|InvalidArgumentException $error) {
            return $this->render($request,$error->getMessage(),$error instanceof AttendanceError?$error->status:400);
        }
    }

    private function render(Request $request,?string $error=null,int $status=200)
    {
        $language = $request->session()->get('lang','de');
        $language = is_string($language) && in_array($language,['de','en','zh'],true) ? $language : 'de';
        $copy = require lang_path($language.'/leave-account.php');
        $data = null;
        try {
            $year = LeaveAccount::year($request->query('year',substr(LeaveAccount::today(),0,4)));
            $target = $request->query('user');
            $effective = $request->query('effective_on');
            if ($effective!==null && !is_string($effective)) { throw new InvalidArgumentException($copy['invalid_date']); }
            $data = $this->vacation->accountPage($year,$target===null?null:VacationCommand::positiveInteger($target),$effective);
        } catch (AuthenticationException|AuthorizationException $failure) { throw $failure; }
        catch (AttendanceError|InvalidArgumentException $failure) {
            $error ??= $failure->getMessage();
            $status = $failure instanceof AttendanceError?$failure->status:400;
        }
        $actor = $this->auth->guard('web')->user();
        return response()->view('chrono.leave-account',[
            'page'=>new AttendancePage(new Copy($language),(int)$actor->getKey(),$actor->username,$actor->role,
                $this->reads->attendanceStatus(),interactions:$this->interactions),
            'leave'=>$data, 'copy'=>$copy, 'leaveError'=>$error,
        ],$status,['Cache-Control'=>'no-store']);
    }
}
