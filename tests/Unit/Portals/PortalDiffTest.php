<?php

namespace Tests\Unit\Portals;

use App\Portals\ListingDraft;
use App\Portals\PortalDiff;
use App\Portals\PortalListing;
use InvalidArgumentException;
use Tests\TestCase;

class PortalDiffTest extends TestCase
{
    private function ours(array $o = []): ListingDraft
    {
        return new ListingDraft(
            dealType: 'sale', propertyType: 'apartment', city: 'tbilisi', district: null, subdistrict: null,
            street: 'Rustaveli', streetNumber: '1', lat: null, lng: null,
            areaTotal: $o['areaTotal'] ?? 55.5, rooms: $o['rooms'] ?? 3, bedrooms: $o['bedrooms'] ?? 2,
            floor: $o['floor'] ?? 4, floorsTotal: $o['floorsTotal'] ?? 9,
            condition: null, buildingStatus: null,
            priceGel: $o['priceGel'] ?? 2073.0, priceUsd: array_key_exists('priceUsd', $o) ? $o['priceUsd'] : 770.0, currency: $o['currency'] ?? 'GEL',
            description: $o['description'] ?? "Line one\nLine two",
            photoUrls: $o['photoUrls'] ?? ['a.jpg', 'b.jpg'], amenitySlugs: [],
            contactName: 'Agent', contactPhone: '555123456',
        );
    }

    private function portal(array $fields, int $photos = 2): PortalListing
    {
        return new PortalListing('active', $fields, $photos, '123', 'https://x.test/123');
    }

    public function test_equal_listings_give_empty_diff(): void
    {
        $portal = $this->portal([
            'priceGel' => 2073, 'priceUsd' => '770.00', 'currency' => 'gel', 'description' => "Line one\r\nLine two  ",
            'rooms' => 3, 'bedrooms' => 2, 'areaTotal' => 55.50, 'floor' => 4, 'floorsTotal' => 9,
        ]);

        $this->assertSame([], PortalDiff::between($this->ours(), $portal));
    }

    public function test_price_difference_gives_one_entry(): void
    {
        $diff = PortalDiff::between($this->ours(), $this->portal(['priceGel' => 2200.0]));

        $this->assertSame(['priceGel' => ['ours' => 2073.0, 'portal' => 2200.0]], $diff);
    }

    public function test_fields_missing_on_portal_are_not_compared(): void
    {
        $this->assertSame([], PortalDiff::between($this->ours(), $this->portal([])));
    }

    public function test_field_missing_in_ours_but_present_on_portal_is_not_compared(): void
    {
        $this->assertSame([], PortalDiff::between($this->ours(['priceUsd' => null]), $this->portal(['priceUsd' => 100.0])));
    }

    public function test_description_line_endings_and_trailing_spaces_are_normalized(): void
    {
        $portal = $this->portal(['description' => "  Line one \r\nLine two\r\n"]);

        $this->assertSame([], PortalDiff::between($this->ours(), $portal));
    }

    public function test_real_description_change_is_reported(): void
    {
        $diff = PortalDiff::between($this->ours(), $this->portal(['description' => 'Other']));

        $this->assertSame(['description'], array_keys($diff));
    }

    public function test_currency_differs_after_uppercase(): void
    {
        $diff = PortalDiff::between($this->ours(), $this->portal(['currency' => 'usd']));

        $this->assertSame(['currency' => ['ours' => 'GEL', 'portal' => 'USD']], $diff);
    }

    public function test_price_compared_to_two_decimals(): void
    {
        $this->assertSame([], PortalDiff::between($this->ours(['priceGel' => 100.004]), $this->portal(['priceGel' => 100.0])));
        $this->assertNotSame([], PortalDiff::between($this->ours(['priceGel' => 100.02]), $this->portal(['priceGel' => 100.0])));
    }

    public function test_photo_count_goes_into_diff(): void
    {
        $diff = PortalDiff::between($this->ours(), $this->portal([], 5));

        $this->assertSame(['photoCount' => ['ours' => 2, 'portal' => 5]], $diff);
    }

    public function test_accept_replaces_only_chosen_field(): void
    {
        $ours = $this->ours();
        $portal = $this->portal(['priceGel' => 2200.0, 'rooms' => 5]);

        $accepted = PortalDiff::accept($ours, $portal, ['priceGel']);

        $this->assertNotSame($ours, $accepted);
        $this->assertSame(2200.0, $accepted->priceGel);
        $this->assertSame(3, $accepted->rooms);
        $this->assertSame(2073.0, $ours->priceGel);
        $this->assertSame($ours->photoUrls, $accepted->photoUrls);
        $this->assertSame($ours->street, $accepted->street);
    }

    public function test_accept_casts_types(): void
    {
        $accepted = PortalDiff::accept($this->ours(), $this->portal(['rooms' => '5', 'areaTotal' => '60.5', 'currency' => 'usd', 'description' => "a\r\nb"]), ['rooms', 'areaTotal', 'currency', 'description']);

        $this->assertSame(5, $accepted->rooms);
        $this->assertSame(60.5, $accepted->areaTotal);
        $this->assertSame('USD', $accepted->currency);
        $this->assertSame("a\nb", $accepted->description);
    }

    public function test_accept_photo_count_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PortalDiff::accept($this->ours(), $this->portal([], 5), ['photoCount']);
    }

    public function test_accept_unknown_field_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PortalDiff::accept($this->ours(), $this->portal(['street' => 'x']), ['street']);
    }

    public function test_accept_field_missing_on_portal_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PortalDiff::accept($this->ours(), $this->portal([]), ['priceGel']);
    }
}
