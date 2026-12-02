<?php

namespace Tests\Feature\Crm;

use App\Enums\DealStatus;
use App\Enums\ViewingOutcome;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ViewingOutcomeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = __DIR__.'/../../../database/migrations/2026_12_01_100000_rename_viewing_outcomes.php';

    private function seedViewings(array $outcomes): void
    {
        $user = User::factory()->create();
        $pin = ListingPin::query()->create([
            'listing_id' => 1, 'pin_key' => 'l1', 'object_id' => ListingObject::factory()->create()->id, 'direction' => 'sale',
            'user_id' => $user->id, 'status' => 'active', 'last_activity_at' => now(),
        ]);
        $deal = Deal::query()->create([
            'listing_pin_id' => $pin->id, 'client_id' => Client::factory()->create()->id,
            'user_id' => $user->id, 'stage' => 'call', 'status' => DealStatus::Open,
        ]);
        foreach ($outcomes as $outcome) {
            DB::table('viewings')->insert(['deal_id' => $deal->id, 'scheduled_at' => now(), 'outcome' => $outcome, 'outcome_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return list<string> */
    private function outcomes(): array
    {
        return DB::table('viewings')->orderBy('id')->pluck('outcome')->all();
    }

    public function test_migration_maps_old_outcomes(): void
    {
        $this->seedViewings(['confirmed', 'failed', 'follow_up', 'unreachable', 'negotiating']);
        $migration = require self::MIGRATION;

        $migration->up();
        $this->assertSame(['success', 'disliked', 'another_meeting', 'no_show', 'negotiating'], $this->outcomes());

        DB::table('viewings')->insert(['deal_id' => DB::table('viewings')->value('deal_id'), 'scheduled_at' => now(), 'outcome' => 'cancelled', 'created_at' => now(), 'updated_at' => now()]);
        $migration->down();
        $this->assertSame(['confirmed', 'failed', 'follow_up', 'unreachable', 'negotiating', 'failed'], $this->outcomes());
    }

    public function test_held_values(): void
    {
        $this->assertFalse(ViewingOutcome::NoShow->held());
        $this->assertFalse(ViewingOutcome::Cancelled->held());
        $this->assertTrue(ViewingOutcome::Negotiating->held());
        $this->assertEqualsCanonicalizing(['success', 'disliked', 'another_meeting', 'negotiating'], ViewingOutcome::heldValues());
    }
}
