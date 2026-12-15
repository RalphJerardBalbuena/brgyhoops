<?php

use App\Http\Controllers\AdminAnnouncementController;
use App\Http\Controllers\AdminTeamApplicationController;
use App\Http\Controllers\AdminTournamentApplicationController;
use App\Http\Controllers\AdminTournamentController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BracketController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\ManagerOpenTournamentController;
use App\Http\Controllers\ManagerTournamentApplicationController;
use App\Http\Controllers\PaymentProofController;
use App\Http\Controllers\PlayerProfileController;
use App\Http\Controllers\PlayerTeamController;
use App\Http\Controllers\StandingController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TournamentController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::get('/login', function () {
    return view('auth.login');
})->name('login');

Route::get('/register', function () {
    return view('auth.register');
})->name('register');

Route::post('/register', [AuthController::class, 'register']);
// Per-account limit is in AuthController::login; this route limit also caps
// one IP spraying many accounts.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/admin', [TournamentController::class, 'adminDashboard'])
        ->name('admin.dashboard');

    // Tournaments
    Route::get('/admin/tournaments', [AdminTournamentController::class, 'index'])
        ->name('admin.tournaments.index');

    Route::get('/admin/tournaments/create', [AdminTournamentController::class, 'create'])
        ->name('admin.tournaments.create');

    Route::post('/admin/tournaments', [AdminTournamentController::class, 'store'])
        ->name('admin.tournaments.store');

    Route::get('/admin/tournaments/{tournament}/edit', [AdminTournamentController::class, 'edit'])
        ->name('admin.tournaments.edit');

    Route::put('/admin/tournaments/{tournament}', [AdminTournamentController::class, 'update'])
        ->name('admin.tournaments.update');

    // Announcements (in-app; drafts visible to admins only)
    Route::resource('/admin/announcements', AdminAnnouncementController::class)
        ->except('show')
        ->parameters(['announcements' => 'announcement'])
        ->names('admin.announcements');

    // S4.9 brackets (generated and saved server-side)
    Route::get('/admin/tournaments/{tournament}/bracket', [BracketController::class, 'admin'])
        ->name('admin.tournaments.bracket');

    Route::post('/admin/tournaments/{tournament}/bracket', [BracketController::class, 'generate'])
        ->name('admin.tournaments.bracket.generate');

    // Team applications
    Route::get('/admin/team-applications', [AdminTeamApplicationController::class, 'index'])
        ->name('admin.team-applications.index');

    Route::patch('/admin/team-applications/{team}/approve', [AdminTeamApplicationController::class, 'approve'])
        ->name('admin.team-applications.approve');

    Route::patch('/admin/team-applications/{team}/reject', [AdminTeamApplicationController::class, 'reject'])
        ->name('admin.team-applications.reject');

    // S4.7 individual player rejection and S4.8 replacement deadline
    Route::patch('/admin/team-applications/{team}/players/{playerId}/reject', [AdminTeamApplicationController::class, 'rejectPlayer'])
        ->whereNumber('playerId')
        ->name('admin.team-applications.players.reject');

    Route::patch('/admin/team-applications/{team}/replacement-deadline', [AdminTeamApplicationController::class, 'setReplacementDeadline'])
        ->name('admin.team-applications.replacement-deadline');

    // S4.3 entry fee payment verification
    Route::patch('/admin/payments/{payment}/approve', [PaymentProofController::class, 'approve'])
        ->name('admin.payments.approve');

    Route::patch('/admin/payments/{payment}/reject', [PaymentProofController::class, 'reject'])
        ->name('admin.payments.reject');

    // Manager tournament applications (separate from team roster applications)
    // The Manager Applications page was merged into Applications.
    Route::permanentRedirect('/admin/tournament-applications', '/admin/team-applications')
        ->name('admin.tournament-applications.index');

    Route::patch('/admin/tournament-applications/{application}/approve', [AdminTournamentApplicationController::class, 'approve'])
        ->name('admin.tournament-applications.approve');

    Route::patch('/admin/tournament-applications/{application}/reject', [AdminTournamentApplicationController::class, 'reject'])
        ->name('admin.tournament-applications.reject');
});

/*
|--------------------------------------------------------------------------
| Tournament Selection (Team Managers & Admins)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:team_manager,admin'])->group(function () {
    Route::get('/tournaments', [TournamentController::class, 'index'])
        ->name('tournaments.index');

    Route::post('/tournaments/{tournament}/select', [TournamentController::class, 'select'])
        ->name('tournaments.select');

    // S4.3: private payment proof, viewable only by admins and the team's manager.
    Route::get('/payments/{payment}/proof', [PaymentProofController::class, 'show'])
        ->name('payments.proof');

    // Schedule & standings (read-only for managers)
    Route::get('/games', [GameController::class, 'index'])
        ->name('games.index');

    Route::get('/standings', [StandingController::class, 'index'])
        ->name('standings.index');
});

/*
|--------------------------------------------------------------------------
| Game Management (Admins only)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/games/create', [GameController::class, 'create'])
        ->name('games.create');

    Route::post('/games', [GameController::class, 'store'])
        ->name('games.store');

    Route::get('/games/{game}/edit', [GameController::class, 'edit'])
        ->name('games.edit');

    Route::put('/games/{game}', [GameController::class, 'update'])
        ->name('games.update');

    Route::delete('/games/{game}', [GameController::class, 'destroy'])
        ->name('games.destroy');

    // Quick score/result entry (live or final) from the schedule page.
    Route::patch('/games/{game}/score', [GameController::class, 'score'])
        ->name('games.score');

    // Manual standings correction with a required reason.
    Route::post('/standings/teams/{team}/adjustments', [StandingController::class, 'adjust'])
        ->name('standings.teams.adjust');

    // Official elimination (releases the manager from the overlap rule)
    Route::patch('/standings/teams/{team}/eliminate', [StandingController::class, 'eliminate'])
        ->name('standings.teams.eliminate');
});

/*
|--------------------------------------------------------------------------
| Team Manager Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:team_manager'])->group(function () {
    Route::get('/manager', [TournamentController::class, 'managerDashboard'])
        ->name('manager.dashboard');

    // Open tournaments (read-only; browsing grants no access)
    Route::get('/manager/open-tournaments', [ManagerOpenTournamentController::class, 'index'])
        ->name('manager.open-tournaments.index');

    Route::get('/manager/open-tournaments/{tournament}', [ManagerOpenTournamentController::class, 'show'])
        ->name('manager.open-tournaments.show');

    // S4.3: the team's manager uploads (or replaces a rejected) payment proof.
    Route::post('/manager/teams/{team}/payment', [PaymentProofController::class, 'store'])
        ->name('manager.teams.payment.store');

    // S4.5: a manager creates their own team in an open tournament before applying.
    Route::post('/manager/open-tournaments/{tournament}/team', [ManagerOpenTournamentController::class, 'storeTeam'])
        ->name('manager.open-tournaments.team.store');

    Route::delete('/manager/open-tournaments/{tournament}/team/{team}', [ManagerOpenTournamentController::class, 'destroyTeam'])
        ->name('manager.open-tournaments.team.destroy');

    // Applying creates a pending application; access follows only from admin approval.
    Route::post('/manager/open-tournaments/{tournament}/apply', [ManagerTournamentApplicationController::class, 'store'])
        ->name('manager.open-tournaments.apply');

    // Teams
    Route::get('/teams', [TeamController::class, 'index'])
        ->name('teams.index');

    Route::get('/teams/create', [TeamController::class, 'create'])
        ->name('teams.create');

    Route::post('/teams', [TeamController::class, 'store'])
        ->name('teams.store');

    Route::get('/teams/{team}/edit', [TeamController::class, 'edit'])
        ->name('teams.edit');

    Route::put('/teams/{team}', [TeamController::class, 'update'])
        ->name('teams.update');

    Route::delete('/teams/{team}', [TeamController::class, 'destroy'])
        ->name('teams.destroy');

    Route::patch('/teams/{team}/submit', [TeamController::class, 'submit'])
        ->name('teams.submit');

    // Player join requests
    Route::get('/manager/player-requests', [PlayerTeamController::class, 'requests'])
        ->name('manager.players.requests');

    Route::patch('/manager/teams/{team}/players/{playerId}/approve', [PlayerTeamController::class, 'approve'])
        ->whereNumber('playerId')
        ->name('manager.players.approve');

    Route::patch('/manager/teams/{team}/players/{playerId}/reject', [PlayerTeamController::class, 'reject'])
        ->whereNumber('playerId')
        ->name('manager.players.reject');
});

/*
|--------------------------------------------------------------------------
| Player Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:player'])->group(function () {
    Route::get('/player/teams', [PlayerTeamController::class, 'index'])
        ->name('player.teams.index');

    Route::post('/player/teams/{team}/request', [PlayerTeamController::class, 'requestToJoin'])
        ->name('player.teams.request');

    Route::post('/player/tournament', [PlayerTeamController::class, 'selectTournament'])
        ->name('player.tournaments.select');

    Route::get('/player/profile', [PlayerProfileController::class, 'edit'])
        ->name('player.profile.edit');

    Route::put('/player/profile', [PlayerProfileController::class, 'update'])
        ->name('player.profile.update');

    Route::get('/player/schedule', [PlayerTeamController::class, 'schedule'])
        ->name('player.schedule');
});

/*
|--------------------------------------------------------------------------
| Public Tournament Dashboard
|--------------------------------------------------------------------------
*/

Route::get('/tournament', [TournamentController::class, 'publicDashboard'])
    ->name('public.dashboard');

Route::get('/tournament/{tournament}', [TournamentController::class, 'publicTournamentDashboard'])
    ->name('public.tournament');

Route::get('/tournament/{tournament}/bracket', [BracketController::class, 'show'])
    ->name('public.bracket');

// Published announcements only.
Route::get('/announcements', [AnnouncementController::class, 'index'])
    ->name('public.announcements');

/*
|--------------------------------------------------------------------------
| Other Pages
|--------------------------------------------------------------------------
*/

Route::get('/forgot-password', function () {
    return view('auth.forgot-password');
})->name('password.request');

// Per-IP caps on top of the broker's one-link-per-account-per-minute limit,
// so the endpoint can't be used to burn the email provider's quota.
Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetLink'])
    ->middleware('throttle:5,1')
    ->name('password.email');

Route::get('/reset-password/{token}', function (string $token) {
    return view('auth.reset-password', [
        'token' => $token,
        'email' => request()->query('email'),
    ]);
})->name('password.reset');

Route::post('/reset-password', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:10,1')
    ->name('password.update');
