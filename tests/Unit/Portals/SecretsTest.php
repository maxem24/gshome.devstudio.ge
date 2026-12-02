<?php

namespace Tests\Unit\Portals;

use App\Portals\Secrets;
use PHPUnit\Framework\TestCase;

class SecretsTest extends TestCase
{
    public function test_drops_keys_containing_secret_words_in_any_case_and_spelling(): void
    {
        $clean = Secrets::scrub([
            'id' => 1, 'idToken' => 'x', 'csrfToken' => 'x', 'apiKey' => 'x', 'api_key' => 'x', 'X-Api-Key' => 'x',
            'access_token' => 'x', 'RefreshToken' => 'x', 'TOKEN' => 'x', 'Global-Authorization' => 'x',
            'Password' => 'x', 'clientSecret' => 'x', 'Set-Cookie' => 'x', 'cookies' => 'x', 'detailsUrl' => 'keep',
        ]);

        $this->assertSame(['id' => 1, 'detailsUrl' => 'keep'], $clean);
    }

    public function test_scrubs_nested_arrays_and_keeps_lists(): void
    {
        $clean = Secrets::scrub([
            'application' => ['success' => true, 'payment' => ['authorization' => 'x', 'sum' => 0]],
            'items' => [['user_password' => 'x', 'n' => 1], ['n' => 2]],
            'headers' => ['Accept' => 'json', 'Authorization' => 'Bearer x'],
        ]);

        $this->assertSame([
            'application' => ['success' => true, 'payment' => ['sum' => 0]],
            'items' => [['n' => 1], ['n' => 2]],
            'headers' => ['Accept' => 'json'],
        ], $clean);
    }

    public function test_values_are_not_inspected(): void
    {
        $this->assertSame(['description' => 'password: token'], Secrets::scrub(['description' => 'password: token']));
    }
}
