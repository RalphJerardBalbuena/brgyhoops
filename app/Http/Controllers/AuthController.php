<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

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
        $throttleKey = 'login:' . Str::lower($credentials['email']) . '|' . $request->ip();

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

            $welcome = 'Welcome back, ' . $user->name . '!';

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
}