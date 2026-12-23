<?php

namespace Tests\Feature\Retention;

use App\Jobs\CheckRetentionSite;
use App\Models\ListingObject;
use App\RealEstate\ListingRefresh;
use App\RealEstate\RealEstateClient;
use App\Retention\SiteState;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class CheckRetentionSiteTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private static function copy(string $status, string $outcome, int $id = 13): array
    {
        return ['id' => $id, 'source' => 'ss_ge', 'source_url' => null, 'status' => $status, 'outcome' => $outcome];
    }

    /** @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private static function state(array $items, string $listing, string $status = 'done', bool $truncated = false, ?string $sortAt = null): array
    {
        return RealEstateFake::refresh([
            'status' => $status, 'truncated' => $truncated, 'items' => $items,
            'listing' => ['status' => $listing, 'sort_at' => $sortAt] + RealEstateFake::listing(['id' => 13]),
        ]);
    }

    /** @return array<string, array{array<string, mixed>, SiteState}> */
    public static function answers(): array
    {
        return [
            'всё снято' => [self::state([self::copy('inactive', 'removed'), self::copy('inactive', 'recent', 14)], 'inactive'), SiteState::Removed],
            'другая копия активна' => [self::state([self::copy('inactive', 'removed'), self::copy('active', 'refreshed', 14)], 'inactive'), SiteState::Active],
            'активно' => [self::state([self::copy('active', 'refreshed')], 'active'), SiteState::Active],
            'не все сайты ответили' => [self::state([self::copy('inactive', 'removed')], 'inactive', 'stale'), SiteState::Unknown],
            'копия не проверена' => [self::state([self::copy('inactive', 'removed'), self::copy('inactive', 'failed', 14)], 'inactive'), SiteState::Unknown],
            'копия ждёт' => [self::state([self::copy('inactive', 'removed'), self::copy('active', 'pending', 14)], 'inactive'), SiteState::Unknown],
            'список обрезан' => [self::state([self::copy('inactive', 'removed')], 'inactive', 'done', true), SiteState::Unknown],
            'копий нет' => [self::state([], 'inactive'), SiteState::Unknown],
            'карточки нет' => [RealEstateFake::refresh(['status' => 'done', 'items' => [self::copy('inactive', 'removed')]]), SiteState::Unknown],
        ];
    }

    /** @param  array<string, mixed>  $answer */
    #[DataProvider('answers')]
    public function test_only_a_full_answer_means_removed(array $answer, SiteState $expected): void
    {
        $this->assertSame($expected, SiteState::fromRefresh(ListingRefresh::fromApi($answer)));
    }

    private function object(): ListingObject
    {
        return ListingObject::factory()->create(['listing_id' => 13, 'site_updated_at' => '2026-12-10T10:00:00+04:00']);
    }

    /** Поставить проверку и забрать ответ: опрос стоит отдельным заданием. */
    private function check(ListingObject $object): void
    {
        $queue = Queue::fake();
        (new CheckRetentionSite($object->id))->handle(app(RealEstateClient::class));
        foreach ($queue->pushed(CheckRetentionSite::class) as $job) {
            $job->handle(app(RealEstateClient::class));
        }
    }

    public function test_active_copy_moves_the_date_forward_only(): void
    {
        Notification::fake();
        $object = $this->object();
        foreach (['2026-12-20T09:00:00+04:00' => '2026-12-20', '2026-12-05T09:00:00+04:00' => '2026-12-20'] as $sortAt => $expected) {
            RealEstateFake::fake(
                refreshPosts: [Http::response(['data' => RealEstateFake::refresh()], 202)],
                refreshGets: [Http::response(['data' => self::state([self::copy('active', 'refreshed')], 'active', sortAt: $sortAt)])],
            );
            $this->check($object);
            $object->refresh();
            $this->assertSame($expected, $object->site_updated_at?->toDateString());
            $this->assertSame(SiteState::Active, $object->site_state);
            $this->assertNotNull($object->site_checked_at);
        }
        Notification::assertNothingSent();
    }

    public function test_removed_is_saved(): void
    {
        RealEstateFake::fake(
            refreshPosts: [Http::response(['data' => self::state([self::copy('inactive', 'recent')], 'inactive')], 202)],
        );
        $object = $this->object();
        $this->check($object);

        $this->assertSame(SiteState::Removed, $object->refresh()->site_state);
        $this->assertSame('2026-12-10', $object->site_updated_at?->toDateString());
        Queue::assertNothingPushed(); // ответ готов сразу
    }

    /** @return array<string, array{Closure}> */
    public static function failures(): array
    {
        return [
            'не найдено (404)' => [fn () => ['refreshPosts' => [Http::response(['error' => ['code' => 'not_found', 'message' => '']], 404)]]],
            'занято' => [fn () => ['refreshPosts' => [Http::response(['error' => ['code' => 'refresh_busy', 'message' => '']], 503, ['Retry-After' => '30'])]]],
            'лимит' => [fn () => ['refreshPosts' => [Http::response(['error' => ['code' => 'rate_limited', 'message' => '']], 429, ['Retry-After' => '30'])]]],
            'проверка потеряна' => [fn () => [
                'refreshPosts' => [Http::response(['data' => RealEstateFake::refresh()], 202)],
                'refreshGets' => [Http::response(['error' => ['code' => 'not_found', 'message' => '']], 404)],
            ]],
            'не все сайты' => [fn () => [
                'refreshPosts' => [Http::response(['data' => RealEstateFake::refresh()], 202)],
                'refreshGets' => [Http::response(['data' => self::state([self::copy('inactive', 'removed')], 'inactive', 'stale')])],
            ]],
        ];
    }

    #[DataProvider('failures')]
    public function test_no_answer_changes_nothing_but_the_attempt(Closure $fake): void
    {
        $object = $this->object();
        $object->forceFill(['site_state' => SiteState::Active, 'site_checked_at' => '2026-12-11T10:00:00+04:00'])->save();
        RealEstateFake::fake(...$fake());
        $this->check($object);
        $object->refresh();

        $this->assertSame(SiteState::Active, $object->site_state);
        $this->assertSame('2026-12-11', $object->site_checked_at?->toDateString());
        $this->assertSame('2026-12-10', $object->site_updated_at?->toDateString());
        $this->assertTrue($object->site_attempted_at?->isToday());
    }
}
