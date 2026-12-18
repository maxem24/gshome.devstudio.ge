<?php

namespace Tests\Support;

use App\Models\PortalAccount;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\PortalError;
use App\Portals\SsGe\SsGeGateway;
use App\Portals\SsGe\SsGeResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Шлюз ss.ge для тестов логики SsGeClient: запросы идут прямо на api-gateway.ss.ge (подменённый Http::fake),
 * как раньше, без сборщика. Семантику шлюза повторяет: обрыв на create — «исход неизвестен», иначе — недоступен.
 * Фото: POST upload-image с {applicationId, photo_url} — тесты видят порядок и id.
 */
final class HttpSsGeGateway implements SsGeGateway
{
    public const API = 'https://api-gateway.ss.ge/v1/';

    /** @var list<string> */
    public static array $sessions = [];

    public static ?string $profileId = null;

    public function __construct(private readonly PortalAccount $account) {}

    /** Подменить шлюз в контейнере на этот. */
    public static function install(?string $profileId = null): void
    {
        self::$sessions = [];
        self::$profileId = $profileId;
        app()->bind(SsGeGateway::class, fn ($app, array $params): SsGeGateway => new self($params['account']));
    }

    public function session(): array
    {
        self::$sessions[] = $this->account->login;

        return ['login' => $this->account->login, 'profile_id' => self::$profileId];
    }

    public function http(string $method, string $path, array $query = [], ?array $json = null, bool $create = false, ?int $draftId = null): SsGeResponse
    {
        $url = self::API.$path.($query === [] ? '' : '?'.http_build_query($query));
        try {
            $response = Http::acceptJson()->asJson()->send($method, $url, $json === null ? [] : ['json' => $json]);
        } catch (ConnectionException) {
            if ($create) {
                throw (new PortalOutcomeUnknown(PortalError::text('gshome.portals.errors.collector_lost_create', [], 'ru'), $draftId === null ? null : (string) $draftId))
                    ->withKey('gshome.portals.errors.collector_lost_create');
            }

            throw (new PortalUnavailable('ss.ge: связь потеряна'))->withKey('gshome.portals.errors.collector_lost');
        }

        return new SsGeResponse($response->status(), $response->json(), $response->body(), $response->header('cf-mitigated') === 'challenge');
    }

    public function upload(string $photoUrl, int $applicationId): SsGeResponse
    {
        return $this->http('POST', 'RealEstate/upload-image', json: ['applicationId' => $applicationId, 'photo_url' => $photoUrl]);
    }
}
