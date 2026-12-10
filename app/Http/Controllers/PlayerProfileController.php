<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A player's own profile: lets existing accounts add their birthdate,
 * which age-limited tournaments need (S4.1). Players only see and edit
 * their own record.
 */
class PlayerProfileController extends Controller
{
    public function edit(): View
    {
        abort_unless(User::supportsBirthdate(), 404);

        return view('player.profile', ['player' => auth()->user()]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless(User::supportsBirthdate(), 404);

        $validated = $request->validate([
            'birthdate' => ['required', 'date', 'before:today', 'after:1900-01-01'],
        ]);

        $request->user()->forceFill(['birthdate' => $validated['birthdate']])->save();

        return redirect()
            ->route('player.profile.edit')
            ->with('success', 'Birthdate saved.');
    }
}
