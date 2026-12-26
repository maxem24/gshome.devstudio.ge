<?php

namespace Tests\Feature\Portals;

use App\Portals\DefaultExtras;
use App\Portals\ListingDraft;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\SsGe\SsGeMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 26.12.2026: набор владельца уходит на портал независимо от данных объявления, пока галочка включена. */
class DefaultExtrasTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return ListingDraft::fromArray($o + [
            'dealType' => 'sale', 'propertyType' => 'apartment', 'city' => 'tbilisi', 'lat' => 41.7, 'lng' => 44.8,
            'areaTotal' => 65.0, 'condition' => 'old_renovation', 'buildingStatus' => 'old_building', 'commercialType' => 'trade',
            'priceGel' => 2332.0, 'currency' => 'GEL', 'description' => 'x',
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111', 'defaultExtras' => true,
        ]);
    }

    public function test_ssge_apartment_gets_every_tile_and_overwritten_status(): void
    {
        $body = (new SsGeMapper)->toDraftBody($this->draft());

        foreach (['balcony', 'basement', 'elevator', 'furniture', 'garage', 'heating', 'naturalGas', 'storage', 'withBuiltInKitchen'] as $key) {
            $this->assertTrue($body[$key] ?? null, $key);
        }
        $this->assertSame([4, 2, 16], [$body['project'], $body['status'], $body['state']]);
    }

    public function test_ssge_sends_only_what_the_form_offers_for_the_type_and_deal(): void
    {
        $this->assertArrayNotHasKey('withBuiltInKitchen', DefaultExtras::ssGeFields($this->draft(['dealType' => 'rent'])));
        $this->assertArrayNotHasKey('elevator', DefaultExtras::ssGeFields($this->draft(['propertyType' => 'house'])));
        $this->assertArrayHasKey('elevator', DefaultExtras::ssGeFields($this->draft(['propertyType' => 'house', 'dealType' => 'rent'])));
        $this->assertArrayNotHasKey('project', DefaultExtras::ssGeFields($this->draft(['propertyType' => 'commercial'])));
    }

    public function test_myhome_create_sends_parameters_and_overwritten_status(): void
    {
        $fields = (new MyHomeMapper)->toFormFields($this->draft(), []);

        $this->assertCount(22, array_filter(array_keys($fields), fn (string $k): bool => str_starts_with($k, 'parameters[')));
        $this->assertSame(['2', '2', '1', '8'], [$fields['parameters[0]'], $fields['status_id'], $fields['condition_id'], $fields['project_type_id']]);
    }

    public function test_myhome_commercial_keeps_the_kind_and_skips_unknown_options(): void
    {
        $draft = $this->draft(['propertyType' => 'commercial']);

        $this->assertSame('9', (new MyHomeMapper)->toFormFields($draft, [])['status_id']);
        $this->assertSame([], array_intersect([47, 43, 44, 45, 46], DefaultExtras::myHomeParameters($draft)));
    }

    public function test_myhome_update_adds_to_what_the_portal_already_has(): void
    {
        $body = (new MyHomeMapper)->toUpdateBody(['parameters' => ['6', 2]], $this->draft());
        $this->assertCount(23, $body['parameters']);
        $this->assertContains(6, $body['parameters']);

        $this->assertSame([6], (new MyHomeMapper)->toUpdateBody(['parameters' => [6]], $this->draft(['defaultExtras' => false]))['parameters']);
    }

    public function test_without_the_checkbox_nothing_changes(): void
    {
        foreach ([false, null] as $off) {
            $draft = $this->draft(['defaultExtras' => $off]);
            $body = (new SsGeMapper)->toDraftBody($draft);
            $fields = (new MyHomeMapper)->toFormFields($draft, []);

            $this->assertSame([453, 12], [$body['status'], $body['state']]);
            $this->assertArrayNotHasKey('balcony', $body);
            $this->assertSame(['1', '2'], [$fields['status_id'], $fields['condition_id']]);
            $this->assertArrayNotHasKey('parameters[0]', $fields);
        }
    }

    public function test_missing_condition_and_status_do_not_block_the_publish(): void
    {
        $empty = ['condition' => null, 'buildingStatus' => null];

        $this->assertSame([], (new MyHomeMapper)->missingForPublish($this->draft($empty)));
        $this->assertSame(['condition', 'building_status'], (new MyHomeMapper)->missingForPublish($this->draft($empty + ['defaultExtras' => false])));
    }
}
