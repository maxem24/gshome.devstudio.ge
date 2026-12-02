<?php

namespace Tests\Unit\Portals;

use App\Portals\LocationResolver;
use App\Portals\LocationSource;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class LocationResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_single_match_gives_id(): void
    {
        $source = new FakeLocationSource([['id' => 782, 'name' => 'III микрорайон']]);

        $match = (new LocationResolver)->resolve('ssge', $source, 'III микрорайон');

        $this->assertSame(782, $match->id);
        $this->assertSame([['id' => 782, 'name' => 'III микрорайон']], $match->candidates);
    }

    public function test_several_matches_give_null_and_candidates(): void
    {
        $found = [['id' => 1, 'name' => 'Ваке'], ['id' => 2, 'name' => 'Ваке-Сабуртало']];

        $match = (new LocationResolver)->resolve('myhome', new FakeLocationSource($found), 'Ваке');

        $this->assertNull($match->id);
        $this->assertSame($found, $match->candidates);
    }

    public function test_nothing_found_gives_null_and_no_candidates(): void
    {
        $match = (new LocationResolver)->resolve('myhome', new FakeLocationSource([]), 'Нигде');

        $this->assertNull($match->id);
        $this->assertSame([], $match->candidates);
    }

    public function test_answer_is_cached_for_a_day_per_portal_and_query(): void
    {
        $source = new FakeLocationSource([['id' => 5, 'name' => 'Сабуртало']]);
        $resolver = new LocationResolver;

        $resolver->resolve('myhome', $source, 'Сабуртало');
        $resolver->resolve('myhome', $source, ' сабуртало ');
        $this->assertSame(1, $source->calls);

        $resolver->resolve('ssge', $source, 'Сабуртало');
        $this->assertSame(2, $source->calls, 'другой портал — другой ключ');

        $this->travel(25)->hours();
        $resolver->resolve('myhome', $source, 'Сабуртало');
        $this->assertSame(3, $source->calls, 'через сутки спрашиваем заново');
    }

    public function test_portal_error_gives_null_and_is_not_cached(): void
    {
        $source = new FakeLocationSource(error: new RuntimeException('портал лёг'));
        $resolver = new LocationResolver;

        $match = $resolver->resolve('ssge', $source, 'Варкетили');

        $this->assertNull($match->id);
        $this->assertSame([], $match->candidates);

        $source->error = null;
        $source->found = [['id' => 9, 'name' => 'Варкетили']];
        $this->assertSame(9, $resolver->resolve('ssge', $source, 'Варкетили')->id, 'ошибку не запоминаем');
    }
}

final class FakeLocationSource implements LocationSource
{
    public int $calls = 0;

    /** @param  list<array{id: int, name: string}>  $found */
    public function __construct(public array $found = [], public ?\Throwable $error = null) {}

    public function searchLocations(string $query): array
    {
        $this->calls++;
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->found;
    }
}
