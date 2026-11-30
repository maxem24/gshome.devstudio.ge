<?php

namespace App\Portals;

use App\Models\PortalAccount;
use App\Portals\Exceptions\PortalAuthFailed;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Логин, пароль и ключ кеша токена учётки агента — общее для MyHomeAuth и SsGeAuth.
 * Пароль нигде не логируется и в сообщения исключений не попадает.
 */
trait AccountCredentials
{
    public function __construct(private readonly PortalAccount $account) {}

    /** Ключ токена: у каждой учётки свой; смена пароля поднимает credentials_version — старый токен не читается. */
    public function cacheKey(): string
    {
        return sprintf('portals:%s:token:%d:%d', $this->account->portal->value, $this->account->id, $this->account->credentials_version);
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
            throw new PortalAuthFailed("{$portalName}: сохранённый пароль не читается (сменился ключ шифрования) — введите пароль заново.");
        }
        $login = $this->account->login;
        if ($login === '' || ! is_string($password) || $password === '') {
            throw new PortalAuthFailed("{$portalName}: у учётки не заданы логин или пароль.");
        }

        return [$login, $password];
    }
}
