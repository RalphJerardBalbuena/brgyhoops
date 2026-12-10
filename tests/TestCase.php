<?php

namespace Tests;

use App\Models\Team;
use App\Models\User;
use App\Support\RosterRules;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Valid tournament and finals formats for the admin tournament form.
     *
     * @return array{tournament_format: string, finals_format: string}
     */
    protected function formatFields(): array
    {
        return ['tournament_format' => 'single_round_robin', 'finals_format' => 'single_game'];
    }

    /**
     * Give the manager their own draft team in the tournament, which S4.5
     * requires before applying. Reuses an existing one.
     */
    protected function giveTeam(User $manager, \App\Models\Tournament $tournament): Team
    {
        $existing = $tournament->teams()->where('user_id', $manager->id)->first();

        if ($existing) {
            return $existing;
        }

        $team = new Team();
        $team->forceFill([
            'tournament_id' => $tournament->id,
            'user_id' => $manager->id,
            'name' => $manager->name . ' Team ' . $manager->id,
            'application_status' => 'draft',
        ])->save();

        return $team;
    }

    /**
     * Put approved players on a team's roster (defaults to the minimum size).
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    protected function fillRoster(Team $team, ?int $count = null)
    {
        $players = User::factory()
            ->count($count ?? RosterRules::minPlayers())
            ->create(['role' => 'player']);

        $team->players()->attach(
            $players->mapWithKeys(fn (User $player) => [$player->id => ['status' => 'approved']])->all()
        );

        return $players;
    }
}
