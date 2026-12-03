<?php

namespace App\Http\Controllers\Auth;

use App\AuditLog;
use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    // session key of the page of the site a customer came from (?back=, .claude/plans/PIANO_PREFERITI.md)
    public const BACK = 'login.back';

    // the login form; ?back=/path (a heart touched as a guest, "My orders"...) is kept for after the login.
    // Only a path of this site: never another host ("//evil.test", "/\\evil.test") nor a full URL
    public function showLoginForm(Request $request)
    {
        $back = $request->query('back');
        self::isSafeBack($back)
            ? $request->session()->put(self::BACK, $back)
            : $request->session()->forget(self::BACK);

        return view('auth.login');
    }

    public static function isSafeBack(mixed $back): bool
    {
        return is_string($back) && strlen($back) <= 255 && preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $back) === 1;
    }

    // one login page for every role: the account decides where it lands (User::homePath).
    // A customer goes back to the page of the site they came from; partners and admins always to their area
    protected function redirectTo(): string
    {
        $user = $this->guard()->user();
        $back = session()->pull(self::BACK);

        if ($user?->hasRole(User::CUSTOMER) && self::isSafeBack($back)) {
            return $back;
        }

        return $user?->homePath() ?? '/';
    }

    // right credentials of a banned account: no session is kept and the reason is shown
    // (only after the password matched, so the form does not reveal which emails are banned)
    protected function authenticated(Request $request, $user)
    {
        if ($user->isBanned()) {
            $this->guard()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([$this->username() => [__('auth.banned')]]);
        }

        // every access to the platform backoffice leaves a trace
        if ($user->isAdmin()) {
            AuditLog::record(AuditLog::ADMIN_LOGIN, $user, actor: $user);
        }
    }

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }
}
