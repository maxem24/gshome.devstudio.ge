<?php

namespace App\Portals;

use App\Models\PortalAccount;
use App\Portals\Exceptions\PortalAuthFailed;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Логин, пароль и ключ кеша токена учётки агента — MyHomeAuth (ss.ge входит руками сборщика агента, см. CollectorSsGeGateway).
 * Пароль нигде не логируется и в сообщения исключений не попадает.
 */
trait AccountCredentials
{
    public function __construct(private readonly PortalAccount $account) {}

    /** Ключ токена — PortalAccount::tokenCacheKey(): его же стирает PortalAccounts::clear(). */
    public function cacheKey(): string
    {
        return $this->account->tokenCacheKey();
    }

    /**
     * @return array{0: string, 1: string} логин и пароль
     *
     * @throws PortalAuthFailed нет логина/пароля или пароль не расшифровывается (сменили APP_KEY)
     */
    private function credentials(string $portalName): array
    {
        try {
            $password = $this->account->password;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (cast 'encrypted' бросает при чтении атрибута)
            throw (new PortalAuthFailed("{$portalName}: сохранённый пароль не читается (сменился ключ шифрования) — введите пароль заново."))
                ->withKey('gshome.portals.errors.password_unreadable', ['portal' => $portalName]);
        }
        $login = $this->account->login;
        if ($login === '' || ! is_string($password) || $password === '') {
            throw (new PortalAuthFailed("{$portalName}: у учётки не заданы логин или пароль."))
                ->withKey('gshome.portals.errors.no_credentials', ['portal' => $portalName]);
        }

        return [$login, $password];
    }
}
