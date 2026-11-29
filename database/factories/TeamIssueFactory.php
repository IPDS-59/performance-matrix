<?php

namespace Database\Factories;

use App\Models\Team;
use App\Models\TeamIssue;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TeamIssue> */
class TeamIssueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'year' => 2026,
            'month' => 10,
            'issue' => $this->faker->sentence(),
            'status' => 'open',
        ];
    }
}
