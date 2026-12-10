<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Responses\Concerns\RedirectsToCurrentTeam;
use App\Services\EmailOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

class EmailOtpVerificationController extends Controller
{
    use RedirectsToCurrentTeam;

    public function store(Request $request, EmailOtpService $otp): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'code.regex' => 'The code must be exactly 6 digits.',
        ]);

        $result = $otp->verify($request->user(), $data['code']);

        if (! $result['ok']) {
            return back()->withErrors(['code' => $result['error']]);
        }

        $redirect = $this->redirectPathForCurrentTeam($request, Fortify::redirects('email-verification'));

        return redirect()->intended($redirect.'?verified=1');
    }
}
