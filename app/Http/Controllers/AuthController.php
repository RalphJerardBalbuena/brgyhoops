<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class AuthController extends Controller
{
    /**
     * Failed login attempts allowed per minute for one email and IP.
     */
    public const MAX_LOGIN_ATTEMPTS = 5;

    public function register(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:6|confirmed',
            'role' => 'required|in:team_manager,player',
            // Players need a birthdate for tournament age eligibility (S4.1).
            'birthdate' => User::supportsBirthdate()
                ? 'required_if:role,player|nullable|date|before:today|after:1900-01-01'
                : 'nullable',
        ]);

        $attributes = [
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
        ];

        if (User::supportsBirthdate() && $request->role === 'player') {
            $attributes['birthdate'] = $request->birthdate;
        }

        User::create($attributes);

        return redirect('/login')->with(
            'success',
            'Account created successfully! You can now log in.'
        );
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // At most 5 failed attempts per minute for an email from one IP.
        $throttleKey = 'login:'.Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors([
                'email' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ])->onlyInput('email');
        }

        if (auth()->attempt($credentials)) {
            RateLimiter::clear($throttleKey);

            $request->session()->regenerate();

            $user = auth()->user();

            $welcome = 'Welcome back, '.$user->name.'!';

            switch ($user->role) {
                case 'admin':
                    return redirect()->route('admin.dashboard')->with('success', $welcome);

                case 'team_manager':
                    return redirect()->route('tournaments.index')->with('success', $welcome);

                case 'player':
                    return redirect()->route('player.teams.index')->with('success', $welcome);

                default:
                    auth()->logout();

                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return redirect('/login')->withErrors([
                        'email' => 'Your account does not have a valid role.',
                    ]);
            }
        }

        RateLimiter::hit($throttleKey, 60);

        return back()->withErrors([
            'email' => 'The email or password is incorrect.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        auth()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with(
            'success',
            'You have been logged out successfully.'
        );
    }

    /**
     * Shown for every valid forgot-password request, so the response never
     * reveals whether an account exists (unknown email, per-account throttle
     * and mail failures all look the same as a sent link).
     */
    public const RESET_LINK_NEUTRAL_MESSAGE = "If an account exists for that email, we've sent a reset link.";

    public function sendPasswordResetLink(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
        ]);

        try {
            Password::sendResetLink($credentials);
        } catch (Throwable $exception) {
            // Mail provider down or misconfigured: log it, but keep the response neutral.
            report($exception);
        }

        return back()->with('success', self::RESET_LINK_NEUTRAL_MESSAGE);
    }

    public function resetPassword(Request $request)
    {
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $status = Password::reset(
            $credentials,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('success', __($status));
        }

        return back()
            ->withErrors(['email' => __($status)])
            ->withInput($request->only('email'));
    }
}
