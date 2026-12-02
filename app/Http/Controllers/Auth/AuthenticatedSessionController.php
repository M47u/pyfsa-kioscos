<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        // rutaDeInicio() y no route('panel') pelado: un admin de plataforma
        // sin comercio asignado (el caso normal de admin:crear) se
        // estrellaba contra el 403 de InitializeTenancyByAuthenticatedUser
        // apenas entraba. Ver el docblock de User::rutaDeInicio().
        // The owner always lands on the dashboard (user decision, 2/12/2026),
        // ignoring the "intended" URL left by an expired session or a deep
        // link; other users keep the intended redirect.
        if ($request->user()->esDueno() && filled($request->user()->comercio_id)) {
            $request->session()->forget('url.intended');

            return redirect()->to($request->user()->rutaDeInicio());
        }

        return redirect()->intended($request->user()->rutaDeInicio());
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
