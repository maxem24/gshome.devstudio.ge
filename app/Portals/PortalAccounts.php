<?php

namespace App\Portals;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\PhoneKind;
use App\Jobs\CheckPortalAccount;
use App\Jobs\SyncCollectorCredentials;
use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalUnavailable;
use App\Portals\SsGe\SsGeClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Учётки агентов на порталах: сохранить, проверить вход (в очереди), стереть.
 * Пароль нигде не выводится: ни в журнал, ни в статус. Текст ошибки портала в базу не пишем.
 */
final class PortalAccounts
{
    /** Живая учётка человека на портале. */
    public function current(User $user, Portal $portal): ?PortalAccount
    {
        return PortalAccount::query()->where('user_id', $user->id)->where('portal', $portal->value)->first();
    }

    /**
     * Пустой пароль при существующей учётке — «оставить прежний». Смена логина или пароля — новая версия
     * учётных данных (ключ кеша токена). После сохранения статус «проверяется», проверка идёт в очереди.
     */
    public function save(User $agent, Portal $portal, string $login, #[\SensitiveParameter] ?string $password, User $by): PortalAccount
    {
        if (! $by->is($agent)) {
            throw new CrmForbidden('Учётку на портале вводит только сам агент.');
        }

        $login = trim($login);
        $password = $password === null || $password === '' ? null : $password;
        $account = $this->current($agent, $portal);

        if ($account === null) {
            if ($password === null) {
                throw new InvalidArgumentException('Для новой учётки нужен пароль.');
            }
            $account = new PortalAccount(['user_id' => $agent->id, 'portal' => $portal, 'credentials_version' => 1]);
        } elseif ($login !== $account->login || $password !== null) {
            $account->credentials_version++;
        }

        $account->login = $login;
        if ($password !== null) {
            $account->password = $password;
        }
        $account->status = PortalAccountStatus::Checking;
        $account->phone_approved = null;
        $account->save();

        Journal::record(Journal::PORTAL_ACCOUNT_SAVED, $account, ['portal' => $portal->value, 'login' => $login], $by);
        // Копия — до проверки: проверка ss.ge идёт руками программы агента и ей нужны эти логин и пароль.
        SyncCollectorCredentials::dispatch($agent->id, $portal, $account->id);
        CheckPortalAccount::dispatch($account->id);

        return $account;
    }

    /**
     * Пробный вход. ss.ge дополнительно сверяет личный номер агента с подтверждёнными на портале.
     * Любой сбой портала — статус, не исключение; настоящая ошибка кода — статус «недоступен» и исключение дальше.
     */
    public function check(PortalAccount $account): PortalAccount
    {
        $status = PortalAccountStatus::Unavailable;
        $phoneApproved = null;

        try {
            $client = PortalClients::for($account->portal, $account, 'acc-'.$account->id.'-'.Str::uuid());
            $client->verify();
            [$status, $phoneApproved] = $client instanceof SsGeClient
                ? $this->checkPhone($account->user, $client)
                : [PortalAccountStatus::Ok, null];
        } catch (PortalAuthFailed) {
            $status = PortalAccountStatus::AuthFailed;
        } catch (PortalUnavailable $e) {
            $status = $this->collectorStatus($e) ?? PortalAccountStatus::Unavailable;
        } catch (PortalException) {
            $status = PortalAccountStatus::Unavailable;
        } finally {
            // Статус сохраняем и при неожиданной ошибке кода: она уйдёт дальше, в Bugsnag.
            $account->status = $status;
            $account->phone_approved = $phoneApproved;
            $account->checked_at = now();
            $account->save();
        }

        return $account;
    }

    /** Портал не принял вход во время действия с объявлением: учётка «вход не удался», пока агент не введёт пароль заново. */
    public function markAuthFailed(PortalAccount $account): void
    {
        $account->status = PortalAccountStatus::AuthFailed;
        $account->checked_at = now();
        $account->save();
    }

    /** Повторная проверка входа без смены учётных данных (версия и пароль остаются): только хозяин учётки. */
    public function recheck(PortalAccount $account, User $by): void
    {
        if ($account->user_id !== $by->id) {
            throw new CrmForbidden('Перепроверить учётку на портале может только сам агент.');
        }

        $account->status = PortalAccountStatus::Checking;
        $account->save();
        CheckPortalAccount::dispatch($account->id);
    }

    /**
     * Стереть учётку: сам агент или владелец группы. Стёртая учётка хранит логин для истории (публикации
     * ссылаются на неё), пароль затирается; токен и замок входа в кеше снимаются.
     */
    public function clear(PortalAccount $account, User $by): void
    {
        $owner = $account->user;
        if (! OrgAccess::canClearPortalAccountOf($by, $owner)) {
            throw new CrmForbidden('Стереть учётку на портале может сам агент или владелец группы.');
        }

        $key = $account->tokenCacheKey();
        DB::transaction(function () use ($account): void {
            // Колонка NOT NULL; мягкое удаление пишет только deleted_at, поэтому пароль — отдельным сохранением.
            $account->password = '';
            $account->save();
            $account->delete();
        });
        Cache::forget($key);
        Cache::lock($key.':lock')->forceRelease();
        SyncCollectorCredentials::dispatch($account->user_id, $account->portal, null);
        Journal::record(Journal::PORTAL_ACCOUNT_CLEARED, $account, ['portal' => $account->portal->value, 'login' => $account->login], $by);
    }

    /** Личный номер агента (первый по id), 9 цифр; нет номера — null. */
    public function agentPhone(User $user): ?string
    {
        $number = $user->phones()->where('kind', PhoneKind::Personal->value)->orderBy('id')->value('number');
        $digits = PhoneScrubber::nineDigits(is_string($number) ? $number : null);

        return $digits === '' ? null : $digits;
    }

    /**
     * @return array{PortalAccountStatus, ?bool}
     *
     * @throws PortalException
     */
    private function checkPhone(User $agent, SsGeClient $client): array
    {
        $phone = $this->agentPhone($agent);
        if ($phone === null) {
            return [PortalAccountStatus::PhoneNotApproved, false];
        }

        $approved = $client->approvedPhones();
        if ($approved === null) {
            return [PortalAccountStatus::Ok, null];
        }

        return in_array($phone, $approved, true)
            ? [PortalAccountStatus::Ok, true]
            : [PortalAccountStatus::PhoneNotApproved, false];
    }

    /** Сбой ss.ge из-за программы агента — свой статус: агенту есть что сделать (привязать, запустить, войти). */
    private function collectorStatus(PortalUnavailable $e): ?PortalAccountStatus
    {
        return match ($e->errorCode()['key'] ?? null) {
            'gshome.portals.errors.collector_not_bound' => PortalAccountStatus::NotBound,
            'gshome.portals.errors.collector_offline', 'gshome.portals.errors.collector_too_old' => PortalAccountStatus::CollectorOffline,
            'gshome.portals.errors.ssge_needs_human' => PortalAccountStatus::NeedsHuman,
            'gshome.portals.errors.ssge_login_limit' => PortalAccountStatus::LoginLimit,
            default => null,
        };
    }
}
