<?php

namespace Database\Factories;

use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PortalAccount> */
class PortalAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'portal' => Portal::MyHome,
            'login' => fake()->unique()->safeEmail(),
            'password' => 'fake-'.fake()->bothify('????####'),
            'status' => PortalAccountStatus::Unchecked,
        ];
    }

    public function portal(Portal $portal): static
    {
        return $this->state(fn (): array => ['portal' => $portal]);
    }

    public function status(PortalAccountStatus $status): static
    {
        return $this->state(fn (): array => ['status' => $status]);
    }
}
