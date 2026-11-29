<?php

namespace Tests\Unit\Portals;

use App\Portals\PhoneScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneScrubberTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function phoneForms(): array
    {
        return [
            'с кодом страны' => ['+995 555 12 34 56'],
            'девять цифр' => ['555123456'],
            'через дефисы' => ['555-12-34-56'],
            'код в скобках' => ['(995) 555 123 456'],
            'без плюса' => ['995555123456'],
            'с двойным нулём' => ['00995 555 123 456'],
            'через точки' => ['555.12.34.56'],
        ];
    }

    #[DataProvider('phoneForms')]
    public function test_removes_phone(string $phone): void
    {
        $out = PhoneScrubber::scrub("Звоните {$phone} после шести.");

        $this->assertSame('Звоните после шести.', $out);
    }

    public function test_keeps_regular_numbers(): void
    {
        $text = '3 комнаты, 60 м², 1300 лари, 5 этаж, 2026 год, 65.5 м²';

        $this->assertSame($text, PhoneScrubber::scrub($text));
    }

    public function test_is_idempotent(): void
    {
        $text = "Тел: +995 555 12 34 56, 555-12-34-56.\n3 комнаты, 1300 лари. (995) 555 123 456";
        $once = PhoneScrubber::scrub($text);

        $this->assertSame($once, PhoneScrubber::scrub($once));
        $this->assertStringNotContainsString('555', $once);
    }

    public function test_removes_known_numbers_in_any_format(): void
    {
        $out = PhoneScrubber::scrub('Городской 32 2 12 34 56 и мобильный', ['+995322123456']);

        $this->assertSame('Городской и мобильный', $out);
    }

    public function test_keeps_line_breaks(): void
    {
        $this->assertSame("Первая\nВторая строка", PhoneScrubber::scrub("Первая\nВторая 555123456 строка"));
    }
}
