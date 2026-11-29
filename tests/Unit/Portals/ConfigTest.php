<?php

namespace Tests\Unit\Portals;

use Tests\Concerns\ReadsConfigDefaults;
use Tests\TestCase;

class ConfigTest extends TestCase
{
    use ReadsConfigDefaults;

    /** Логин и пароль порталов живут только в .env: из конфига читаются переменные, а не значения. */
    public function test_myhome_username_is_read_from_env(): void
    {
        $this->assertSame('agency-login', $this->withEnv('services', 'myhome.username', ['MYHOME_USERNAME' => 'agency-login']));
    }

    public function test_ssge_password_is_read_from_env(): void
    {
        $this->assertSame('secret', $this->withEnv('services', 'ssge.password', ['SS_PASSWORD' => 'secret']));
    }

    /** Без переменной портал выключен: ничего не публикуется, пока владелец не включит явно. */
    public function test_portals_are_disabled_by_default(): void
    {
        $this->assertFalse($this->configDefault('services', 'myhome.enabled', 'PORTALS_ENABLED'));
        $this->assertFalse($this->configDefault('services', 'ssge.enabled', 'PORTALS_ENABLED'));
    }

    public function test_portals_enabled_flag_is_read_from_env(): void
    {
        $this->assertTrue($this->withEnv('services', 'ssge.enabled', ['PORTALS_ENABLED' => 'true']));
    }

    /** BUGSNAG_FILTERS дополняет default-список: без дубликатов и без пустых строк. */
    public function test_bugsnag_filters_env_extends_defaults_without_duplicates(): void
    {
        $filters = $this->withEnv('bugsnag', 'filters', ['BUGSNAG_FILTERS' => 'foo, password']);

        $this->assertSame(
            ['password', 'authorization', 'global-authorization', 'access_token', 'refresh_token', 'accesstoken', 'refreshtoken', 'foo'],
            $filters
        );
    }

    public function test_portal_timeout_is_thirty_seconds(): void
    {
        $this->assertSame(30, config('services.myhome.timeout'));
        $this->assertSame(30, config('services.ssge.timeout'));
    }

    /**
     * Читает конфиг-файл с заданными переменными окружения и восстанавливает их после.
     * Переменные не заданы в env — значение null (дефолт), так же как в configDefault.
     */
    private function withEnv(string $file, string $key, array $env): mixed
    {
        $names = array_keys($env);
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv("{$name}={$env[$name]}");
            $_ENV[$name] = $env[$name];
            $_SERVER[$name] = $env[$name];
        }

        try {
            return data_get(require config_path("{$file}.php"), $key);
        } finally {
            foreach ($saved as $name => [$getenv, $envValue, $serverValue]) {
                if ($getenv === false) {
                    putenv($name);
                } else {
                    putenv("{$name}={$getenv}");
                }
                if ($envValue === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $envValue;
                }
                if ($serverValue === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $serverValue;
                }
            }
        }
    }

    /** PhotoFetcher закрепляет IP через CURLOPT_RESOLVE: без ext-curl защита от SSRF не работает. */
    public function test_composer_requires_ext_curl(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('ext-curl', $composer['require']);
        $this->assertTrue(extension_loaded('curl'));
    }
}
