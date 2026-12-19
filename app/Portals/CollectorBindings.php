<?php

namespace App\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Models\PortalAccount;
use App\Models\User;
use App\RealEstate\Collector\BindingStatus;
use App\RealEstate\Collector\CollectorApi;
use App\RealEstate\Collector\CollectorApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Связка агента с его программой JS Home Pro (сборщик Real Estate) и копия его учёток порталов на сайте Real Estate.
 * PUT учёток идемпотентен на стороне сайта (без смены логина и пароля профиль не стирается), поэтому досылаем
 * все учётки после каждой новой связки: bound стал true или программа другая (имя мака).
 */
final class CollectorBindings
{
    private const TTL_SECONDS = 20;

    private const DOWN = 'down';

    public function __construct(private readonly CollectorApi $api) {}

    /** @return array{code: string, expires_at: CarbonImmutable} */
    public function issueCode(User $agent): array
    {
        if (! $agent->role->hasTeam()) {
            throw new CrmForbidden('Программу привязывают агент и тимлид — те, кто публикует.');
        }

        return $this->api->issueCode($agent);
    }

    /** Статус связки для экрана: из кеша на 20 с, чтобы карточка объекта не дёргала сайт на каждый рендер. */
    public function status(User $agent): BindingStatus
    {
        $cached = Cache::get($this->key($agent));
        if ($cached instanceof BindingStatus) {
            return $cached;
        }
        if ($cached === self::DOWN) {
            throw new CollectorApiException('unavailable', 0); // сайт молчал только что: не ждать его на каждой карточке
        }
        try {
            $status = $this->api->binding($agent);
        } catch (CollectorApiException $e) {
            Cache::put($this->key($agent), self::DOWN, self::TTL_SECONDS);

            throw $e;
        }
        Cache::put($this->key($agent), $status, self::TTL_SECONDS);

        return $status;
    }

    /** Свежий статус; новая связка — дослать все учётки агента. */
    public function reconcile(User $agent): BindingStatus
    {
        $before = Cache::get($this->key($agent).':seen');
        $status = $this->api->binding($agent);
        Cache::put($this->key($agent), $status, self::TTL_SECONDS);

        $isNew = ! $before instanceof BindingStatus || ! $before->bound || $before->name !== $status->name;
        if ($status->bound && $isNew) {
            $this->pushAll($agent); // не дошло — «увиденной» связка не станет, следующий рендер дошлёт снова
        }
        Cache::forever($this->key($agent).':seen', $status);

        return $status;
    }

    public function pushAll(User $agent): void
    {
        foreach (PortalAccount::query()->where('user_id', $agent->id)->get() as $account) {
            $this->pushAccount($account);
        }
    }

    /** Копия логина и пароля на сайт. Агент не привязан — тихо: досылка будет после связки. */
    public function pushAccount(PortalAccount $account): void
    {
        $password = $account->readablePassword();
        if ($password === null) {
            return; // пароль не читается — нечего копировать; агенту покажут «введите пароль заново»
        }
        try {
            $this->api->putCredentials($account->user_id, $account->portal->value, $account->login, $password, $account->collectorVersion());
        } catch (CollectorApiException $e) {
            if ($e->errorCode !== 'not_bound') {
                throw $e;
            }
        }
    }

    public function clear(int $userId, Portal $portal): void
    {
        try {
            $this->api->clearCredentials($userId, $portal->value);
        } catch (CollectorApiException $e) {
            if ($e->errorCode !== 'not_bound') {
                throw $e;
            }
        }
    }

    public function unbind(User $agent): void
    {
        $this->api->unbind($agent);
        $this->forget($agent);
    }

    public function forget(User $agent): void
    {
        Cache::forget($this->key($agent));
        Cache::forget($this->key($agent).':seen');
    }

    private function key(User $agent): string
    {
        return 'collector-binding:'.$agent->id;
    }
}
