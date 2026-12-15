<?php

namespace Tests\Feature\Sheets;

use App\Crm\Journal;
use App\Enums\Direction;
use App\Jobs\WriteListingSheetRow;
use App\Models\Company;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\Sheets\ListingSheet;
use App\Sheets\PublicationSheetRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class WriteListingSheetRowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        // Выгрузка в Google выключена с 15.12.2026; эти тесты проверяют её саму.
        config(['services.google_sheets.enabled' => true]);
        Cache::flush();
        ListingSheetTest::fakeCredentials();
        $this->company = Company::factory()->create(['google_spreadsheet_id' => ListingSheetTest::SHEET_ID]);
        $lead = User::factory()->teamLead($this->company, Direction::Rent)->create();
        $this->nino = User::factory()->agent($lead)->create(['name' => 'Agent Nino']);
    }

    private function published(Portal $portal = Portal::MyHome, array $o = []): PortalPublication
    {
        $object = ListingObject::factory()->create(['listing_id' => 13, 'object_key' => 'l:13-'.$portal->value]);
        $pin = ListingPin::query()->firstOrCreate(['listing_id' => 13, 'user_id' => $this->nino->id], [
            'pin_key' => 'l13', 'direction' => Direction::Rent, 'status' => ListingPin::ACTIVE,
            'object_id' => $object->id, 'last_activity_at' => now(),
        ]);
        $draft = new ListingDraft(
            'rent', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', 41.7, 44.8, 80.0, 3, 2, 4, 9, 'white_frame', null,
            2400.0, 900.0, 'USD', 'Nice flat', [], [], 'Agent Nino', '555000111',
        );

        return PortalPublication::query()->create($o + [
            'listing_pin_id' => $pin->id, 'user_id' => $this->nino->id,
            'portal_account_id' => PortalAccount::factory()->portal($portal)->create(['user_id' => $this->nino->id])->id,
            'portal' => $portal, 'status' => PublicationStatus::Published, 'contact_name' => 'Agent Nino', 'contact_phone' => '555000111',
            'payload' => $draft->toArray(), 'external_id' => 'EXT-'.$portal->value, 'external_number' => '21000555',
            'external_url' => 'https://www.myhome.ge/pr/21000555', 'published_at' => Carbon::parse('2026-12-10 12:30:00', 'Asia/Tbilisi'),
        ]);
    }

    private function runJob(PortalPublication $row): void
    {
        app()->call([new WriteListingSheetRow($row->id), 'handle']);
    }

    /** @return list<list<mixed>> записанные строки данных (без заголовка) */
    private function written(): array
    {
        return Http::recorded(fn (Request $r): bool => str_contains($r->url(), ':append'))
            ->map(fn ($pair) => $pair[0]->data()['values'][0])
            ->reject(fn (array $v): bool => $v === ListingSheet::HEADER)
            ->values()->all();
    }

    public function test_writes_one_row_with_listing_id_and_portal_number_and_marks_the_publication(): void
    {
        ListingSheetTest::fakeGoogle([ListingSheet::HEADER]);
        $row = $this->published();

        $this->runJob($row);

        $this->assertSame([[
            '13', 'myhome', '21000555', 'https://www.myhome.ge/pr/21000555', 'rent', '900', 'USD',
            'Vake', 'Chavchavadze 5', '3', '80', 'Agent Nino', '2026-12-10 12:30',
        ]], $this->written());
        $row->refresh();
        $this->assertNotNull($row->sheet_row_at);
        $this->assertNull($row->sheet_error);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_SHEET_WRITTEN)->count());
    }

    public function test_second_run_of_the_same_publication_does_not_append_again(): void
    {
        ListingSheetTest::fakeGoogle([ListingSheet::HEADER]);
        $row = $this->published();

        $this->runJob($row);
        $this->runJob($row);

        $this->assertCount(1, $this->written());
    }

    public function test_company_without_spreadsheet_sends_nothing(): void
    {
        Http::fake();
        $this->company->update(['google_spreadsheet_id' => null]);
        $row = $this->published();

        $this->runJob($row);

        Http::assertNothingSent();
        $this->assertNull($row->refresh()->sheet_row_at);
        $this->assertNull($row->sheet_error);
    }

    public function test_google_failure_keeps_publication_published_and_marks_the_sheet_error(): void
    {
        ListingSheetTest::fakeGoogle([ListingSheet::HEADER], 403);
        $row = $this->published();

        $this->runJob($row);

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNull($row->sheet_row_at);
        $this->assertNotNull($row->sheet_error);
        $failed = Activity::query()->where('event', Journal::PORTAL_SHEET_FAILED)->sole();
        $this->assertSame(403, $failed->getExtraProperty('status'));
    }

    public function test_not_published_row_is_not_written(): void
    {
        ListingSheetTest::fakeGoogle([ListingSheet::HEADER]);
        $row = $this->published(Portal::MyHome, ['status' => PublicationStatus::Draft, 'external_id' => null]);

        $this->runJob($row);

        $this->assertSame([], $this->written());
    }

    public function test_myhome_and_ssge_of_one_object_give_two_rows(): void
    {
        ListingSheetTest::fakeGoogle([ListingSheet::HEADER]);

        $this->runJob($this->published(Portal::MyHome));
        $this->runJob($this->published(Portal::SsGe));

        $this->assertSame(['myhome', 'ssge'], array_map(fn (array $r): string => $r[1], $this->written()));
    }

    public function test_retry_from_the_card_is_refused_when_the_row_is_already_written(): void
    {
        $row = $this->published(Portal::MyHome, ['sheet_row_at' => now()]);

        $this->expectException(PortalRejected::class);
        app(Publications::class)->retrySheetRow($row, $this->nino);
    }

    public function test_killed_or_crashed_job_marks_the_sheet_error_for_the_card(): void
    {
        $row = $this->published();

        (new WriteListingSheetRow($row->id))->failed(new \RuntimeException('timeout'));

        $this->assertNotNull($row->refresh()->sheet_error);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_SHEET_FAILED)->count());
    }

    public function test_crashed_job_after_a_written_row_does_not_mark_an_error(): void
    {
        $row = $this->published(Portal::MyHome, ['sheet_row_at' => now()]);

        (new WriteListingSheetRow($row->id))->failed(new \RuntimeException('timeout'));

        $this->assertNull($row->refresh()->sheet_error);
    }

    public function test_published_at_is_written_in_tbilisi_time_whatever_the_app_timezone(): void
    {
        $row = $this->published();
        $tz = date_default_timezone_get();
        try {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');
            $row->published_at = Carbon::parse('2026-12-10 08:30:00', 'UTC');

            $this->assertSame('2026-12-10 12:30', PublicationSheetRow::of($row)[12]);
        } finally {
            date_default_timezone_set($tz);
        }
    }
}
