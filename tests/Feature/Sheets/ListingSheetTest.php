<?php

namespace Tests\Feature\Sheets;

use App\Models\Company;
use App\Sheets\ListingSheet;
use App\Sheets\SheetWriteFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Спека 2026-12-09-google-sheets: values.append на лист компании, заголовки на пустом листе. */
class ListingSheetTest extends TestCase
{
    use RefreshDatabase;

    public const SHEET_ID = '1AbCsheet';

    protected function setUp(): void
    {
        parent::setUp();
        // Выгрузка в Google выключена с 15.12.2026; эти тесты проверяют её саму.
        config(['services.google_sheets.enabled' => true]);
        Cache::flush();
        self::fakeCredentials();
    }

    /** Ключ сервисного аккаунта — настоящий RSA, иначе подпись JWT не собрать. */
    public static function fakeCredentials(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'gsheets').'.json';
        file_put_contents($path, json_encode([
            'type' => 'service_account', 'client_email' => 'gshome@test.iam.gserviceaccount.com',
            'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['services.google_sheets.credentials' => $path]);

        return $path;
    }

    /** @param  list<list<string>>  $existing  что уже лежит в первой строке листа */
    public static function fakeGoogle(array $existing = [], int $appendStatus = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'sheets.googleapis.com/*:append*' => Http::response(['updates' => ['updatedRows' => 1]], $appendStatus),
            'sheets.googleapis.com/*' => Http::response(['values' => $existing]),
        ]);
    }

    private function company(): Company
    {
        return Company::factory()->create(['google_spreadsheet_id' => self::SHEET_ID, 'google_sheet_name' => null]);
    }

    public function test_empty_sheet_gets_header_then_row(): void
    {
        self::fakeGoogle();

        app(ListingSheet::class)->append($this->company(), ['13', 'myhome', '555', 'https://x', 'rent']);

        $appends = Http::recorded(fn (Request $r): bool => str_contains($r->url(), ':append'))->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(2, $appends);
        $this->assertSame(ListingSheet::HEADER, $appends[0]->data()['values'][0]);
        $this->assertSame(['13', 'myhome', '555', 'https://x', 'rent'], $appends[1]->data()['values'][0]);
        $this->assertStringContainsString(self::SHEET_ID, $appends[1]->url());
        $this->assertStringContainsString(rawurlencode("'Listings'!A1"), $appends[1]->url());
        $this->assertSame('Bearer ya29.test', $appends[1]->header('Authorization')[0]);
    }

    public function test_sheet_with_header_gets_only_the_row(): void
    {
        self::fakeGoogle([ListingSheet::HEADER]);

        app(ListingSheet::class)->append($this->company(), ['13']);

        Http::assertSentCount(3); // токен, чтение A1, одна запись
    }

    public function test_google_error_is_a_short_failure_without_response_body(): void
    {
        self::fakeGoogle([ListingSheet::HEADER], 403);

        try {
            app(ListingSheet::class)->append($this->company(), ['13']);
            $this->fail('Expected failure');
        } catch (SheetWriteFailed $e) {
            $this->assertSame(403, $e->status);
            $this->assertStringNotContainsString('gserviceaccount', $e->getMessage());
        }
    }

    public function test_enabled_needs_both_spreadsheet_id_and_key_file(): void
    {
        $sheet = app(ListingSheet::class);
        $this->assertTrue($sheet->enabledFor($this->company()));
        $this->assertFalse($sheet->enabledFor(Company::factory()->create()));
        $this->assertFalse($sheet->enabledFor(null));

        config(['services.google_sheets.credentials' => '/nowhere/key.json']);
        $this->assertFalse($sheet->enabledFor($this->company()));
    }

    public function test_unauthorized_answer_forgets_the_cached_token(): void
    {
        self::fakeGoogle([ListingSheet::HEADER], 401);
        foreach ([1, 2] as $attempt) {
            try {
                app(ListingSheet::class)->append($this->company(), ['13']);
            } catch (SheetWriteFailed) {
            }
        }

        // Второй раз снова пошли за токеном, а не взяли отозванный из кеша.
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'oauth2')));
    }
}
