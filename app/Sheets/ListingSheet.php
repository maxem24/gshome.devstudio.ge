<?php

namespace App\Sheets;

use App\Models\Company;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Таблица компании в Google Sheets (спека 2026-12-09-google-sheets): одна строка на успешную публикацию.
 * Только values.append, без чтения строк и без правки: двусторонней синхронизации нет.
 */
class ListingSheet
{
    public const DEFAULT_SHEET = 'Listings';

    /** @var list<string> */
    public const HEADER = ['listing_id', 'portal', 'portal_number', 'portal_url', 'deal', 'price', 'currency', 'district', 'street', 'rooms', 'area', 'agent', 'published_at'];

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    public function enabledFor(?Company $company): bool
    {
        // Выключено 15.12.2026: вместо таблицы Google — реестр в GS Home с выгрузкой в Excel.
        return config('services.google_sheets.enabled', false)
            && $company !== null && filled($company->google_spreadsheet_id) && $this->credentials() !== null;
    }

    /**
     * @param  list<string>  $row
     *
     * @throws SheetWriteFailed
     */
    public function append(Company $company, array $row): void
    {
        $id = rawurlencode((string) $company->google_spreadsheet_id);
        $sheet = str_replace("'", "''", filled($company->google_sheet_name) ? (string) $company->google_sheet_name : self::DEFAULT_SHEET);
        $range = rawurlencode("'{$sheet}'!A1");

        // Две записи подряд в пустой лист не должны дать два заголовка.
        $lock = Cache::lock('sheets:company:'.$company->id, 60);
        try {
            $lock->block(10);
            $first = $this->send(fn (PendingRequest $http) => $http->get(self::API.$id.'/values/'.$range));
            if (($first['values'] ?? []) === []) {
                $this->appendValues($id, $range, self::HEADER);
            }
            $this->appendValues($id, $range, $row);
        } catch (LockTimeoutException) {
            throw new SheetWriteFailed(null, 'Google Sheets is busy');
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<string>  $values
     *
     * @throws SheetWriteFailed
     */
    private function appendValues(string $id, string $range, array $values): void
    {
        // RAW: улица или описание с «=» не станут формулой.
        $this->send(fn (PendingRequest $http) => $http->post(
            self::API.$id.'/values/'.$range.':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS',
            ['values' => [$values]],
        ));
    }

    /**
     * @param  \Closure(PendingRequest): Response  $call
     * @return array<string, mixed>
     *
     * @throws SheetWriteFailed
     */
    private function send(\Closure $call): array
    {
        try {
            $response = $call(Http::withToken($this->token())->acceptJson()->timeout((int) config('services.google_sheets.timeout', 8)));
        } catch (ConnectionException) {
            throw new SheetWriteFailed(null, 'Google Sheets is unreachable');
        }
        if (! $response->successful()) {
            if ($response->status() === 401) {
                $this->forgetToken(); // ключ сменили или токен отозван: следующая попытка возьмёт новый
            }
            throw new SheetWriteFailed($response->status());
        }

        return (array) $response->json();
    }

    private function forgetToken(): void
    {
        $key = $this->credentials();
        if ($key !== null) {
            Cache::forget($this->tokenKey($key['client_email']));
        }
    }

    private function tokenKey(string $email): string
    {
        return 'sheets:token:'.sha1($email);
    }

    /** @throws SheetWriteFailed */
    private function token(): string
    {
        $key = $this->credentials() ?? throw new SheetWriteFailed(null, 'Google Sheets key is missing');

        return Cache::remember($this->tokenKey($key['client_email']), 3000, function () use ($key): string {
            $now = time();
            $segments = [
                $this->base64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
                $this->base64(json_encode([
                    'iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => $key['token_uri'],
                    'iat' => $now, 'exp' => $now + 3600,
                ], JSON_THROW_ON_ERROR)),
            ];
            if (! openssl_sign(implode('.', $segments), $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new SheetWriteFailed(null, 'Google Sheets key is invalid');
            }
            $segments[] = $this->base64($signature);

            try {
                $response = Http::asForm()->timeout((int) config('services.google_sheets.timeout', 8))->post($key['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => implode('.', $segments),
                ]);
            } catch (ConnectionException) {
                throw new SheetWriteFailed(null, 'Google auth is unreachable');
            }
            $token = $response->json('access_token');
            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new SheetWriteFailed($response->status(), 'Google auth failed');
            }

            return $token;
        });
    }

    /** @return array{client_email: string, private_key: string, token_uri: string}|null */
    private function credentials(): ?array
    {
        $path = config('services.google_sheets.credentials');
        if (! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        try {
            $json = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($json) || ! is_string($json['client_email'] ?? null) || ! is_string($json['private_key'] ?? null)) {
            return null;
        }

        return [
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
            'token_uri' => is_string($json['token_uri'] ?? null) ? $json['token_uri'] : 'https://oauth2.googleapis.com/token',
        ];
    }

    private function base64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
