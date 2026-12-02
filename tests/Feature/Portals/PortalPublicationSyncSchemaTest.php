<?php

namespace Tests\Feature\Portals;

use App\Enums\Direction;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PublicationStatus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalPublicationSyncSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_30_100000_add_draft_and_sync_to_portal_publications.php';

    private function row(array $o = []): array
    {
        static $n = 0;
        $n++;

        return array_merge([
            'listing_pin_id' => $o['listing_pin_id'] ?? $this->pin()->id,
            'user_id' => User::factory()->create()->id,
            'portal' => 'myhome', 'status' => 'queued',
            'contact_name' => 'A', 'contact_phone' => '555123456',
            'payload' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ], $o);
    }

    private function pin(): ListingPin
    {
        $object = ListingObject::factory()->create();

        return ListingPin::query()->create([
            'listing_id' => $object->listing_id, 'pin_key' => $object->object_key,
            'direction' => Direction::Rent, 'user_id' => User::factory()->create()->id, 'status' => ListingPin::ACTIVE,
            'object_id' => $object->id, 'last_activity_at' => now(),
        ]);
    }

    public function test_new_columns_exist(): void
    {
        foreach (['draft_id', 'external_number', 'portal_state', 'synced_at', 'diff', 'action'] as $column) {
            $this->assertTrue(Schema::hasColumn('portal_publications', $column), $column);
        }
    }

    public function test_action_check_rejects_unknown_value(): void
    {
        foreach (['save_draft', 'publish', 'collect', 'pull', 'push', 'delete_draft'] as $action) {
            DB::table('portal_publications')->insert($this->row(['status' => 'failed', 'action' => $action]));
        }
        $this->assertSame(6, DB::table('portal_publications')->count());

        $this->expectException(QueryException::class);
        DB::table('portal_publications')->insert($this->row(['status' => 'failed', 'action' => 'bogus']));
    }

    public function test_draft_is_active_for_unique_index(): void
    {
        $pin = $this->pin();
        DB::table('portal_publications')->insert($this->row(['listing_pin_id' => $pin->id, 'status' => 'draft']));

        $this->expectException(QueryException::class);
        DB::table('portal_publications')->insert($this->row(['listing_pin_id' => $pin->id, 'status' => 'queued']));
    }

    public function test_enum_draft_is_active(): void
    {
        $this->assertTrue(PublicationStatus::Draft->isActive());
        $this->assertSame('draft', PublicationStatus::Draft->value);
    }

    public function test_model_casts_new_columns(): void
    {
        $pin = $this->pin();
        $p = PortalPublication::create([
            'listing_pin_id' => $pin->id, 'user_id' => $pin->user_id, 'portal' => Portal::MyHome,
            'status' => PublicationStatus::Draft, 'contact_name' => 'A', 'contact_phone' => '555123456',
            'payload' => [], 'draft_id' => 'd1', 'external_number' => '77', 'action' => 'pull',
            'portal_state' => ['status' => 'active'], 'diff' => ['priceGel' => ['ours' => 1, 'portal' => 2]],
            'synced_at' => now(),
        ])->fresh();

        $this->assertSame(['status' => 'active'], $p->portal_state);
        $this->assertSame(2, $p->diff['priceGel']['portal']);
        $this->assertNotNull($p->synced_at->timestamp);
        $this->assertSame('d1', $p->draft_id);
    }

    public function test_rollback_turns_draft_into_failed_and_removes_columns(): void
    {
        DB::table('portal_publications')->insert($this->row(['status' => 'draft']));

        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--realpath' => false, '--force' => true]);

        $this->assertSame('failed', DB::table('portal_publications')->value('status'));
        $this->assertFalse(Schema::hasColumn('portal_publications', 'diff'));
        $this->assertFalse(Schema::hasColumn('portal_publications', 'draft_id'));
    }
}
