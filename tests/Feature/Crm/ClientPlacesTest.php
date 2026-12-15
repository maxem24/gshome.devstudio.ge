<?php

namespace Tests\Feature\Crm;

use App\Crm\ClientPlaces;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ClientPlacesTest extends TestCase
{
    public function test_district_without_subdistricts_is_its_own_option(): void
    {
        RealEstateFake::configure();
        $row = fn (int $id, string $title, ?string $slug = null): array => [
            'id' => $id, 'slug' => $slug ?? (string) $id, 'title_ka' => $title, 'title_ru' => $title,
        ];
        Http::fake(function (Request $request) use ($row) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                str_ends_with($path, '/dictionaries/cities') => Http::response(['data' => [$row(1, 'Тбилиси', 'tbilisi')]]),
                str_ends_with($path, '/dictionaries/districts') => Http::response(['data' => [
                    $row(10, 'Ваке'), $row(5, 'Крцаниси-Мтацминда'),
                ]]),
                str_ends_with($path, '/dictionaries/subdistricts') && ($query['district_id'] ?? null) === '10' => Http::response(['data' => [$row(101, 'Ваке-центр')]]),
                str_ends_with($path, '/dictionaries/subdistricts') && ($query['district_id'] ?? null) === '5' => Http::response(['data' => []]),
                default => Http::response('no', 500),
            };
        });

        $this->assertSame([
            's:101' => 'Ваке · Ваке-центр',
            'd:5' => 'Крцаниси-Мтацминда',
        ], ClientPlaces::options());
        $this->assertSame([
            'Ваке' => ['s:101' => 'Ваке-центр'],
            'Крцаниси-Мтацминда' => ['d:5' => 'Крцаниси-Мтацминда'],
        ], ClientPlaces::grouped());
    }
}
