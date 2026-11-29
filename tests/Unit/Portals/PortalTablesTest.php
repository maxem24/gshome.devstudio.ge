<?php

namespace Tests\Unit\Portals;

use App\Portals\PortalTables;
use Tests\TestCase;

class PortalTablesTest extends TestCase
{
    public function test_known_values_come_from_the_spec(): void
    {
        $this->assertSame(1, PortalTables::id('myhome', 'deal_types', 'sale'));
        $this->assertSame(2, PortalTables::id('myhome', 'deal_types', 'rent'));
        $this->assertSame(1, PortalTables::id('myhome', 'property_types', 'apartment'));
        $this->assertSame(5, PortalTables::id('myhome', 'conditions', 'white_frame'));
        $this->assertSame(1, PortalTables::id('myhome', 'building_statuses', 'old_building'));
        $this->assertSame(2, PortalTables::id('myhome', 'building_statuses', 'new_building'));
        $this->assertSame(3, PortalTables::id('myhome', 'building_statuses', 'under_construction'));
        $this->assertSame(1, PortalTables::id('myhome', 'currencies', 'GEL'));
        $this->assertSame(2, PortalTables::id('myhome', 'currencies', 'USD'));
        $this->assertSame(1, PortalTables::id('myhome', 'cities', 'tbilisi'));

        $this->assertSame(1, PortalTables::id('ssge', 'deal_types', 'rent'));
        $this->assertSame(5, PortalTables::id('ssge', 'property_types', 'apartment'));
        $this->assertSame(95, PortalTables::id('ssge', 'cities', 'tbilisi'));
        $this->assertSame(16, PortalTables::id('ssge', 'conditions', 'newly_renovated'));
        $this->assertSame(453, PortalTables::id('ssge', 'building_statuses', 'old_building'));
        $this->assertSame(1, PortalTables::id('ssge', 'currencies', 'GEL'));
    }

    public function test_unknown_slug_gives_null_not_a_guess(): void
    {
        $this->assertNull(PortalTables::id('myhome', 'conditions', 'no_such_slug'));
        $this->assertNull(PortalTables::id('ssge', 'deal_types', 'sale'), 'продажа на ss.ge пока не снята');
        $this->assertNull(PortalTables::id('ssge', 'no_such_table', 'x'));
        $this->assertNull(PortalTables::id('myhome', 'deal_types', null));
    }

    public function test_city_is_found_by_title_in_any_language(): void
    {
        $this->assertSame('tbilisi', PortalTables::citySlug('Тбилиси'));
        $this->assertSame('tbilisi', PortalTables::citySlug('თბილისი'));
        $this->assertSame('tbilisi', PortalTables::citySlug(' tbilisi '));
        $this->assertNull(PortalTables::citySlug('Батуми'));
        $this->assertNull(PortalTables::citySlug(null));
    }
}
