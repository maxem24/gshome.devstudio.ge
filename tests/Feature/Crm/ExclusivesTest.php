<?php

namespace Tests\Feature\Crm;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Exclusives;
use App\Crm\Journal;
use App\Crm\ListingObjects;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Models\Client;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Спека 2026-12-09-exclusive-rent: отметка на объекте аренды и на клиенте аренды. */
class ExclusivesTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->teamLead(null, Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
    }

    private function pin(User $holder, ?ListingObject $object = null, Direction $direction = Direction::Rent): ListingPin
    {
        $object ??= ListingObject::factory()->create(['direction' => $direction]);

        return ListingPin::query()->create([
            'listing_id' => $object->listing_id, 'pin_key' => 'l'.$object->listing_id.'-'.$holder->id, 'object_id' => $object->id,
            'direction' => $direction, 'user_id' => $holder->id, 'status' => ListingPin::ACTIVE, 'last_activity_at' => now(),
        ]);
    }

    public function test_holder_marks_and_unmarks_a_rent_object_with_journal(): void
    {
        $pin = $this->pin($this->nino);
        $service = app(Exclusives::class);

        $this->assertTrue($service->toggleObject($pin, $this->nino));
        $object = $pin->object()->firstOrFail();
        $this->assertNotNull($object->exclusive_at);
        $this->assertSame($this->nino->id, $object->exclusive_by);

        $this->assertFalse($service->toggleObject($pin->refresh(), $this->nino));
        $object->refresh();
        $this->assertNull($object->exclusive_at);
        $this->assertNull($object->exclusive_by);

        $this->assertSame(1, Activity::query()->where('event', Journal::OBJECT_EXCLUSIVE_SET)->count());
        $this->assertSame(1, Activity::query()->where('event', Journal::OBJECT_EXCLUSIVE_UNSET)->count());
    }

    public function test_mark_is_one_per_object_and_another_participant_can_remove_it(): void
    {
        $object = ListingObject::factory()->create();
        $mine = $this->pin($this->nino, $object);
        $other = User::factory()->agent(User::factory()->teamLead(null, Direction::Rent)->create())->create();
        $theirs = $this->pin($other, $object);

        app(Exclusives::class)->toggleObject($mine, $this->nino);
        $this->assertNotNull($theirs->object()->firstOrFail()->exclusive_at);

        // «Повторное нажатие снимает» — у любого, кто ведёт участие в этом объекте.
        $this->assertFalse(app(Exclusives::class)->toggleObject($theirs, $other));
        $this->assertNull($object->refresh()->exclusive_at);
    }

    public function test_lead_marks_through_the_agents_pin(): void
    {
        $pin = $this->pin($this->nino);

        $this->assertTrue(app(Exclusives::class)->toggleObject($pin, $this->lead));
    }

    public function test_sale_object_and_stranger_are_refused(): void
    {
        $sale = $this->pin($this->nino, null, Direction::Sale);
        try {
            app(Exclusives::class)->toggleObject($sale, $this->nino);
            $this->fail('Sale object must be refused.');
        } catch (CrmForbidden) {
        }
        $this->assertNull($sale->object()->firstOrFail()->exclusive_at);

        $rent = $this->pin($this->nino);
        $stranger = User::factory()->agent(User::factory()->teamLead(null, Direction::Rent)->create())->create();
        $this->expectException(CrmForbidden::class);
        app(Exclusives::class)->toggleObject($rent, $stranger);
    }

    public function test_closed_object_is_refused(): void
    {
        $pin = $this->pin($this->nino, ListingObject::factory()->closed()->create());

        $this->expectException(CrmForbidden::class);
        app(Exclusives::class)->toggleObject($pin, $this->nino);
    }

    public function test_merge_keeps_the_mark_of_the_absorbed_object(): void
    {
        $keep = ListingObject::factory()->create();
        $gone = ListingObject::factory()->create(['exclusive_at' => now(), 'exclusive_by' => $this->nino->id]);

        app(ListingObjects::class)->merge($keep, $gone);

        $keep->refresh();
        $this->assertNotNull($keep->exclusive_at);
        $this->assertSame($this->nino->id, $keep->exclusive_by);
    }

    public function test_merge_does_not_overwrite_an_existing_mark(): void
    {
        $other = User::factory()->create();
        $at = now()->subDay();
        $keep = ListingObject::factory()->create(['exclusive_at' => $at, 'exclusive_by' => $other->id]);
        $gone = ListingObject::factory()->create(['exclusive_at' => now(), 'exclusive_by' => $this->nino->id]);

        app(ListingObjects::class)->merge($keep, $gone);

        $this->assertSame($other->id, $keep->refresh()->exclusive_by);
    }

    public function test_rent_client_is_marked_by_whoever_may_edit_it(): void
    {
        $client = Client::factory()->create(['created_by' => $this->nino->id, 'tags' => [ClientTag::Tenant->value]]);

        $this->assertTrue(app(Exclusives::class)->toggleClient($client, $this->nino));
        $client->refresh();
        $this->assertNotNull($client->exclusive_at);
        $this->assertSame($this->nino->id, $client->exclusive_by);
        $this->assertSame(1, Activity::query()->where('event', Journal::CLIENT_EXCLUSIVE_SET)->count());

        $this->assertFalse(app(Exclusives::class)->toggleClient($client, $this->nino));
        $this->assertNull($client->refresh()->exclusive_at);
        $this->assertSame(1, Activity::query()->where('event', Journal::CLIENT_EXCLUSIVE_UNSET)->count());
    }

    public function test_buyer_only_client_and_stranger_are_refused(): void
    {
        $buyer = Client::factory()->create(['created_by' => $this->nino->id, 'tags' => [ClientTag::Buyer->value]]);
        try {
            app(Exclusives::class)->toggleClient($buyer, $this->nino);
            $this->fail('Buyer-only client must be refused.');
        } catch (CrmForbidden) {
        }

        $landlord = Client::factory()->create(['tags' => [ClientTag::Landlord->value]]);
        $this->expectException(CrmForbidden::class);
        app(Exclusives::class)->toggleClient($landlord, $this->nino); // не автор, сделок нет — правки нет
    }
}
