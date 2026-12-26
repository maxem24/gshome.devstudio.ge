<?php

namespace Tests\Feature\Portals;

use App\Enums\Direction;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PortalAccountModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_is_encrypted_in_database_and_decrypted_by_model(): void
    {
        $account = PortalAccount::factory()->for(User::factory()->create())->create(['password' => 'S3cret-pass']);

        $raw = DB::table('portal_accounts')->where('id', $account->id)->value('password');

        $this->assertNotSame('S3cret-pass', $raw);
        $this->assertStringNotContainsString('S3cret-pass', $raw);
        $this->assertSame('S3cret-pass', $account->fresh()->password);
    }

    public function test_password_is_hidden_from_serialization(): void
    {
        $account = PortalAccount::factory()->for(User::factory()->create())->create(['password' => 'S3cret-pass']);

        $this->assertArrayNotHasKey('password', $account->toArray());
        $this->assertStringNotContainsString('S3cret-pass', $account->toJson());
    }

    public function test_casts_and_defaults(): void
    {
        $account = PortalAccount::factory()->for(User::factory()->create())->portal(Portal::SsGe)->create();
        $account = $account->fresh();

        $this->assertSame(Portal::SsGe, $account->portal);
        $this->assertSame(PortalAccountStatus::Unchecked, $account->status);
        $this->assertSame(1, $account->credentials_version);
        $this->assertNull($account->phone_approved);
    }

    public function test_one_live_account_per_user_and_portal(): void
    {
        $user = User::factory()->create();
        $first = PortalAccount::factory()->for($user)->portal(Portal::MyHome)->create();

        // Другой портал и другой человек — можно.
        PortalAccount::factory()->for($user)->portal(Portal::SsGe)->create();
        PortalAccount::factory()->for(User::factory()->create())->portal(Portal::MyHome)->create();

        try {
            // Вложенная транзакция = savepoint: после ошибки Postgres внешняя остаётся рабочей.
            DB::transaction(fn () => PortalAccount::factory()->for($user)->portal(Portal::MyHome)->create());
            $this->fail('Второй живой аккаунт не должен сохраниться.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $first->delete();

        $this->assertNotNull(PortalAccount::factory()->for($user)->portal(Portal::MyHome)->create()->id);
    }

    public function test_check_constraints_reject_foreign_values(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('portal_accounts')->insert([
            'user_id' => $user->id, 'portal' => 'olx', 'login' => 'a@b.ge', 'password' => 'x',
            'status' => 'unchecked', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_status_check_constraint_rejects_foreign_value(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('portal_accounts')->insert([
            'user_id' => $user->id, 'portal' => 'myhome', 'login' => 'a@b.ge', 'password' => 'x',
            'status' => 'banned', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_user_has_portal_accounts_relation(): void
    {
        $user = User::factory()->create();
        $account = PortalAccount::factory()->for($user)->create();

        $this->assertTrue($user->portalAccounts->contains($account));
        $this->assertTrue($account->user->is($user));
    }

    public function test_only_auth_failed_and_phone_not_approved_block_publishing(): void
    {
        $blocking = [PortalAccountStatus::AuthFailed, PortalAccountStatus::PhoneNotApproved];

        foreach (PortalAccountStatus::cases() as $status) {
            $this->assertSame(in_array($status, $blocking, true), $status->blocksPublishing(), $status->value);
        }
        $this->assertSame(
            ['unchecked', 'checking', 'ok', 'auth_failed', 'unavailable', 'phone_not_approved', 'not_bound', 'collector_offline', 'needs_human', 'login_limit'],
            array_map(fn (PortalAccountStatus $s): string => $s->value, PortalAccountStatus::cases()),
        );
    }

    public function test_publication_accepts_portal_account_id(): void
    {
        $user = User::factory()->create();
        $object = ListingObject::factory()->create();
        $pin = ListingPin::query()->create([
            'listing_id' => $object->listing_id, 'pin_key' => $object->object_key,
            'direction' => Direction::Rent, 'user_id' => $user->id, 'status' => ListingPin::ACTIVE,
            'object_id' => $object->id, 'last_activity_at' => now(),
        ]);
        $account = PortalAccount::factory()->for($user)->create();

        $publication = PortalPublication::query()->create([
            'listing_pin_id' => $pin->id, 'user_id' => $pin->user_id, 'portal' => Portal::MyHome,
            'status' => 'queued', 'contact_name' => 'A', 'contact_phone' => '+995555000000',
            'payload' => [], 'portal_account_id' => $account->id,
        ]);

        $this->assertTrue($publication->fresh()->account->is($account));
    }
}
