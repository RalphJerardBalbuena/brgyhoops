<?php

namespace App\Support;

use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentApplication;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Manager tournament applications: submission, approval and rejection.
 *
 * Eligibility is rechecked inside each transaction. The *Problems() methods
 * return reasons an action is not allowed (empty when it is).
 *
 * Scheduling rule (S3.11): a manager may not take part in two tournaments
 * whose dates overlap (inclusive) while still active in one of them. A
 * manager is released from a tournament once all of their approved teams
 * there have been officially eliminated (teams.eliminated_at). Only
 * participation (a tournament_user row) counts; pending applications do not,
 * but every approval rechecks the rule. Submit and approve lock the manager's
 * user row so concurrent requests for the same manager run one at a time.
 *
 * A manager may have only one pending application at a time. When one is
 * approved, the manager's other pending applications that now overlap it
 * are closed with status "conflict" (kept, not deleted). A conflict-closed
 * application can be resubmitted once the manager is eligible again (e.g.
 * after elimination); it is reopened in place.
 *
 * A rejected application is final as a record but does not block the
 * manager: they may apply to the same tournament again (for example after
 * uploading a missing proof of payment). Each such reapplication is a new
 * pending row; earlier rejected rows are kept as history. At most one
 * pending or approved application per manager and tournament is allowed.
 *
 * Workspace access is granted only by approve(), which adds the
 * tournament_user row in the same transaction as the status change.
 */
class TournamentApplications
{
    public const DUPLICATE = 'You have already applied to this tournament.';

    /**
     * Application statuses that block another application to the same
     * tournament. Rejected (and conflict-closed) ones do not.
     */
    public const ACTIVE_STATUSES = ['pending', 'approved'];

    /**
     * The manager's most recent application to the tournament, if any.
     * Earlier (rejected) applications are kept as history.
     */
    public static function latestApplication(User $manager, Tournament $tournament): ?TournamentApplication
    {
        return $tournament->applications()
            ->where('user_id', $manager->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Reasons the manager may not apply to the tournament.
     *
     * @return array<int, string>
     */
    public static function submissionProblems(User $manager, Tournament $tournament): array
    {
        if ($manager->role !== 'team_manager') {
            return ['Only team managers can apply to tournaments.'];
        }

        if (! $tournament->isOpenForApplications()) {
            return ['This tournament is no longer accepting applications.'];
        }

        if ($tournament->users()->whereKey($manager->id)->exists()) {
            return ['You are already assigned to this tournament.'];
        }

        // At most one active (pending or approved) application per manager
        // and tournament. After a rejection the manager may apply again as a
        // new application; a conflict-closed one is reopened (see submit()).
        if (in_array(self::latestApplication($manager, $tournament)?->status, self::ACTIVE_STATUSES, true)) {
            return [self::DUPLICATE];
        }

        $pending = $manager->tournamentApplications()
            ->where('status', 'pending')
            ->with('tournament')
            ->first();

        if ($pending) {
            return [
                'You already have a pending application for '.($pending->tournament?->name ?? 'another tournament').'. '
                .'You can apply to another tournament once an administrator has reviewed it.',
            ];
        }

        if ($conflicts = self::conflictingTournaments($manager, $tournament)) {
            return [
                'You are still taking part in '.self::names($conflicts)
                .self::overlapReason($conflicts, $tournament, ', which overlaps these dates. ')
                .'You can apply once your team has been eliminated there or that tournament has ended.',
            ];
        }

        // S4.5: the manager applies with their own team in this tournament.
        $team = self::ownTeam($manager, $tournament);

        if (! $team) {
            return [self::NO_TEAM];
        }

        // A paid tournament needs an uploaded proof first (pending review is
        // enough; a rejected proof must be replaced).
        if (! self::hasUsableProof($team)) {
            return [self::NO_PROOF];
        }

        return [];
    }

    public const NO_TEAM = 'Create your team for this tournament before applying.';

    public const NO_PROOF = 'Upload your proof of payment before applying. A rejected proof must be replaced with a new one.';

    /**
     * Whether the team has a proof of payment that counts for applying:
     * uploaded and awaiting review, or verified. Free tournaments need none.
     */
    public static function hasUsableProof(Team $team): bool
    {
        $tournament = $team->tournament;

        if (! Tournament::supportsEntryFee() || ! $tournament?->requiresPayment()) {
            return true;
        }

        return in_array($team->payment()->value('status'), ['pending', 'approved'], true);
    }

    /**
     * Limit teams to those players may see and join: the manager has
     * participation (tournament_user) or a pending application in the team's
     * tournament. A pre-application team, or one whose manager was rejected,
     * stays hidden (finding #5).
     */
    public static function scopeOpenToPlayers($query): void
    {
        $query->where(function ($query) {
            $query->whereExists(fn ($assigned) => $assigned->from('tournament_user')
                ->whereColumn('tournament_user.tournament_id', 'teams.tournament_id')
                ->whereColumn('tournament_user.user_id', 'teams.user_id'))
                ->orWhereExists(fn ($applied) => $applied->from('tournament_applications')
                    ->whereColumn('tournament_applications.tournament_id', 'teams.tournament_id')
                    ->whereColumn('tournament_applications.user_id', 'teams.user_id')
                    ->where('tournament_applications.status', 'pending'));
        });
    }

    public static function teamIsOpenToPlayers(Team $team): bool
    {
        return Team::whereKey($team->id)->where(fn ($query) => self::scopeOpenToPlayers($query))->exists();
    }

    /**
     * Reasons the manager may not delete their pre-application team, empty
     * when allowed. Only an unused draft may go: no pending or approved
     * application, no workspace access, and no players, payment or games.
     *
     * @return array<int, string>
     */
    public static function teamDeletionProblems(User $manager, Team $team): array
    {
        if ($manager->role !== 'team_manager' || (int) $team->user_id !== (int) $manager->id) {
            return ['You can only delete your own team.'];
        }

        $tournament = $team->tournament;

        if (($team->application_status ?? 'draft') !== 'draft') {
            return ['Only a team that has not been submitted can be deleted here.'];
        }

        if ($tournament->users()->whereKey($manager->id)->exists()) {
            return ['You take part in this tournament; manage the team from your workspace instead.'];
        }

        if ($tournament->applications()->where('user_id', $manager->id)->whereIn('status', ['pending', 'approved'])->exists()) {
            return ['This team is part of an active application and cannot be deleted.'];
        }

        if (DB::table('player_team')->where('team_id', $team->id)->exists()) {
            return ['Players have requested or joined this team, so it cannot be deleted.'];
        }

        // Games, payment and bracket checks shared with the workspace delete.
        return RosterRules::deletionProblems($team);
    }

    /**
     * The manager's own team in the tournament that can be entered, or null.
     *
     * Ownership and tournament association come from the stored team row
     * (teams.user_id and teams.tournament_id), never from the request.
     */
    public static function ownTeam(User $manager, Tournament $tournament): ?Team
    {
        return $tournament->teams()
            ->where('user_id', $manager->id)
            ->whereNull('eliminated_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Tournaments the manager still actively takes part in that overlap the
     * given tournament. Dated ranges are compared inclusively (a shared
     * start/end day counts).
     *
     * Where either side has no dates (a legacy record), an overlap cannot be
     * ruled out, so participation that has not ended (upcoming or ongoing)
     * counts as a conflict. No dates are assumed or written.
     *
     * @return array<int, Tournament>
     */
    public static function conflictingTournaments(User $manager, Tournament $tournament): array
    {
        $query = $manager->tournaments()->where('tournaments.id', '!=', $tournament->id);

        if (self::hasDates($tournament)) {
            $query->where(function ($query) use ($tournament) {
                $query->where(function ($dated) use ($tournament) {
                    $dated->whereNotNull('tournaments.start_date')
                        ->whereNotNull('tournaments.end_date')
                        ->whereDate('tournaments.start_date', '<=', $tournament->end_date->toDateString())
                        ->whereDate('tournaments.end_date', '>=', $tournament->start_date->toDateString());
                })->orWhere(function ($undated) {
                    $undated->where(fn ($missing) => $missing->whereNull('tournaments.start_date')->orWhereNull('tournaments.end_date'))
                        ->whereIn('tournaments.status', Tournament::MANAGEABLE_STATUSES);
                });
            });
        } else {
            $query->manageable();
        }

        return $query
            ->orderBy('tournaments.start_date')
            ->get()
            ->reject(fn (Tournament $other) => self::isReleasedFrom($manager, $other))
            ->values()
            ->all();
    }

    /**
     * Whether the manager is released from a tournament they are assigned to:
     * they have approved teams there and every one has been eliminated.
     * Assigned without an approved team still counts as taking part.
     */
    public static function isReleasedFrom(User $manager, Tournament $tournament): bool
    {
        $teams = $tournament->teams()
            ->where('user_id', $manager->id)
            ->where('application_status', 'approved')
            ->get();

        return $teams->isNotEmpty() && $teams->every(fn ($team) => $team->isEliminated());
    }

    private static function hasDates(Tournament $tournament): bool
    {
        return $tournament->start_date !== null && $tournament->end_date !== null;
    }

    /**
     * Why the conflicting tournaments block the given one: a real date overlap,
     * or missing dates on either side (an overlap cannot be ruled out).
     *
     * @param  array<int, Tournament>  $conflicts
     */
    private static function overlapReason(array $conflicts, Tournament $tournament, string $datedOverlap): string
    {
        if (! self::hasDates($tournament)) {
            return '. This tournament has no dates set yet, so it may overlap. ';
        }

        $undated = array_values(array_filter($conflicts, fn (Tournament $other) => ! self::hasDates($other)));

        if ($undated === []) {
            return $datedOverlap;
        }

        return '. '.self::names($undated).(count($undated) === 1 ? ' has' : ' have')
            .' no dates set, so an overlap cannot be ruled out. ';
    }

    /**
     * @param  array<int, Tournament>  $tournaments
     */
    private static function names(array $tournaments): string
    {
        return collect($tournaments)->pluck('name')->join(', ', ' and ');
    }

    /**
     * Lock the manager's user row so concurrent submissions and approvals for
     * the same manager are serialized (a no-op on SQLite, which serializes
     * writes itself).
     */
    private static function lockManager(int $managerId): ?User
    {
        return User::whereKey($managerId)->lockForUpdate()->first();
    }

    /**
     * Submit a pending application. Returns the problems, empty on success.
     *
     * @return array<int, string>
     */
    public static function submit(User $manager, Tournament $tournament): array
    {
        try {
            return DB::transaction(function () use ($manager, $tournament) {
                $manager = self::lockManager($manager->id) ?? $manager;
                $tournament = Tournament::whereKey($tournament->id)->lockForUpdate()->first();

                if (! $tournament) {
                    return ['This tournament is no longer accepting applications.'];
                }

                if ($problems = self::submissionProblems($manager, $tournament)) {
                    return $problems;
                }

                $existing = self::latestApplication($manager, $tournament);

                if ($existing?->status === 'conflict') {
                    // Reopen the conflict-closed application (same row; it was
                    // closed automatically, not by an admin decision).
                    $now = now();
                    $reopened = TournamentApplication::whereKey($existing->id)
                        ->where('status', 'conflict')
                        ->update([
                            'status' => 'pending',
                            'admin_review_note' => null,
                            'reviewed_at' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                    return $reopened === 1 ? [] : [self::DUPLICATE];
                }

                // First application, or a fresh one after a rejection: always
                // a new row, so the rejected application stays as history.
                $tournament->applications()->create(['user_id' => $manager->id]);

                // Safety net: if another active application appeared meanwhile,
                // undo this one rather than keep two.
                $active = $tournament->applications()
                    ->where('user_id', $manager->id)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->count();

                if ($active > 1) {
                    throw new DuplicateApplication;
                }

                return [];
            });
        } catch (UniqueConstraintViolationException|DuplicateApplication) {
            // A concurrent submission won the race; nothing of ours was kept.
            return [self::DUPLICATE];
        }
    }

    /**
     * Reasons the application may not be approved.
     *
     * @return array<int, string>
     */
    public static function approvalProblems(TournamentApplication $application): array
    {
        if ($application->status !== 'pending') {
            return ['This application has already been reviewed.'];
        }

        if ($application->manager?->role !== 'team_manager') {
            return ['The applicant is no longer a team manager. Reject the application instead.'];
        }

        if (! $application->tournament?->isOpenForApplications()) {
            return ['This tournament has already started, so the application can no longer be approved. Reject it instead.'];
        }

        if ($conflicts = self::conflictingTournaments($application->manager, $application->tournament)) {
            return [
                "{$application->manager->name} is still taking part in ".self::names($conflicts)
                .self::overlapReason($conflicts, $application->tournament, ', which overlaps this tournament. ')
                .'Approve only after their team has been eliminated there, or reject the application.',
            ];
        }

        return [];
    }

    /**
     * Approve a pending application and grant workspace access.
     * Returns the problems, empty on success.
     *
     * @return array<int, string>
     */
    public static function approve(TournamentApplication $application): array
    {
        return DB::transaction(function () use ($application) {
            // Lock the manager first (same order as submit()), then the application.
            self::lockManager($application->user_id);

            $locked = TournamentApplication::with(['tournament', 'manager'])
                ->whereKey($application->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return ['This application no longer exists.'];
            }

            if ($problems = self::approvalProblems($locked)) {
                return $problems;
            }

            if (! self::markReviewed($locked, 'approved', null)) {
                return ['This application has already been reviewed.'];
            }

            $locked->tournament->users()->syncWithoutDetaching([$locked->user_id]);

            self::closeOverlappingPending($locked);

            return [];
        });
    }

    /**
     * After an approval, close the manager's other pending applications that
     * the overlap rule now blocks (status "conflict", with a note). Runs inside
     * the approval transaction; each is closed only if still pending.
     */
    private static function closeOverlappingPending(TournamentApplication $approved): void
    {
        $others = TournamentApplication::with('tournament')
            ->where('user_id', $approved->user_id)
            ->where('status', 'pending')
            ->whereKeyNot($approved->id)
            ->get();

        foreach ($others as $other) {
            if (! $other->tournament) {
                continue;
            }

            $conflictIds = collect(self::conflictingTournaments($approved->manager, $other->tournament))->pluck('id');

            if ($conflictIds->contains($approved->tournament_id)) {
                self::markReviewed(
                    $other,
                    'conflict',
                    "Closed automatically: it overlaps {$approved->tournament->name}, which was approved for this manager."
                );
            }
        }
    }

    /**
     * Reject a pending application, with an optional reason.
     * Returns the problems, empty on success.
     *
     * @return array<int, string>
     */
    public static function reject(TournamentApplication $application, ?string $note): array
    {
        return DB::transaction(function () use ($application, $note) {
            $locked = TournamentApplication::whereKey($application->id)->lockForUpdate()->first();

            if (! $locked) {
                return ['This application no longer exists.'];
            }

            if ($locked->status !== 'pending' || ! self::markReviewed($locked, 'rejected', $note)) {
                return ['This application has already been reviewed.'];
            }

            return [];
        });
    }

    /**
     * Move a pending application to a reviewed status. The status condition
     * makes this a compare-and-set, so only one review can ever succeed.
     */
    private static function markReviewed(TournamentApplication $application, string $status, ?string $note): bool
    {
        $now = now();

        return TournamentApplication::whereKey($application->id)
            ->where('status', 'pending')
            ->update([
                'status' => $status,
                'admin_review_note' => $note,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }
}
