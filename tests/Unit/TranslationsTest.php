<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Тексты интерфейса есть на всех трёх языках (19.12.2026). */
class TranslationsTest extends TestCase
{
    private const LOCALES = ['ka', 'ru', 'en'];

    #[DataProvider('files')]
    public function test_every_key_and_parameter_exists_in_all_languages(string $file): void
    {
        $texts = [];
        foreach (self::LOCALES as $locale) {
            $texts[$locale] = Arr::dot(require lang_path("{$locale}/{$file}.php"));
        }
        foreach (['ru', 'en'] as $locale) {
            $this->assertSame([], array_keys(array_diff_key($texts['ka'], $texts[$locale])), "{$file}: нет в {$locale}");
            $this->assertSame([], array_keys(array_diff_key($texts[$locale], $texts['ka'])), "{$file}: нет в ka, есть в {$locale}");
        }
        foreach (self::LOCALES as $locale) {
            foreach ($texts[$locale] as $key => $text) {
                $this->assertTrue($text === [] || (is_string($text) && trim($text) !== ''), "{$locale}/{$file}.{$key}: пусто");
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return ['gshome' => ['gshome'], 'telegram' => ['telegram']];
    }

    public function test_every_key_used_in_code_is_translated(): void
    {
        $missing = [];
        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                preg_match_all('/[\'"]((?:gshome|telegram)\.[a-z0-9_]+(?:\.[A-Za-z0-9_]+)+)[\'"]\s*[,)]/', $file->getContents(), $m);
                foreach (array_unique($m[1]) as $key) {
                    foreach (self::LOCALES as $locale) {
                        if (! app('translator')->hasForLocale($key, $locale)) {
                            $missing[] = "{$locale} {$key} ({$file->getRelativePathname()})";
                        }
                    }
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_form_errors_speak_georgian(): void
    {
        app()->setLocale('ka');
        $this->assertMatchesRegularExpression('/\p{Georgian}/u', __('validation.required', ['attribute' => 'x']));
        $this->assertMatchesRegularExpression('/\p{Georgian}/u', __('filament-tables::table.loading'));
    }
}
