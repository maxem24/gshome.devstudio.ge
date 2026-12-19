<?php

namespace App\Models;

use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use Carbon\Carbon;
use Database\Factories\PortalAccountFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Учётка агента на портале. Меняется только через App\Portals\PortalAccounts.
 * Пароль — только для входа: зашифрован, скрыт из toArray()/toJson(), в журнал и логи не попадает.
 *
 * @property int $user_id
 * @property Portal $portal
 * @property string $login
 * @property string $password
 * @property PortalAccountStatus $status
 * @property ?Carbon $checked_at
 * @property ?bool $phone_approved
 * @property int $credentials_version
 */
#[Fillable(['user_id', 'portal', 'login', 'password', 'status', 'checked_at', 'phone_approved', 'credentials_version'])]
#[Hidden(['password'])]
class PortalAccount extends Model
{
    /** @use HasFactory<PortalAccountFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'portal' => Portal::class,
            'password' => 'encrypted',
            'status' => PortalAccountStatus::class,
            'checked_at' => 'datetime',
            'phone_approved' => 'boolean',
            'credentials_version' => 'integer',
        ];
    }

    /** Значения по умолчанию совпадают с базой, чтобы свежесозданная модель не ждала refresh. */
    protected $attributes = [
        'status' => 'unchecked',
        'credentials_version' => 1,
    ];

    /** Ключ токена в кеше: у каждой учётки свой; смена пароля поднимает credentials_version — старый токен не читается. */
    /**
     * Пароль для копии на сайт Real Estate; null — не задан или не расшифровывается (сменили APP_KEY).
     * Не бросает: такая учётка лечится вводом пароля заново, а не ошибкой страницы.
     */
    public function readablePassword(): ?string
    {
        try {
            $password = $this->password;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (cast 'encrypted' бросает при чтении атрибута)
            return null;
        }

        return is_string($password) && $password !== '' ? $password : null;
    }

    /**
     * Версия учётных данных для Real Estate (PUT credentials): растёт при каждой смене логина или пароля и после
     * стирания учётки (новая учётка — больший id). Меньшая версия на сайте молча игнорируется.
     */
    public function collectorVersion(): int
    {
        return $this->id * 1_000_000 + $this->credentials_version;
    }

    public function tokenCacheKey(): string
    {
        return sprintf('portals:%s:token:%d:%d', $this->portal->value, $this->id, $this->credentials_version);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
