<?php

namespace App\Telegram;

use App\Models\Company;
use App\Models\User;

/** Итог `/start <код>`: что сказать в ответ и кого привязали. */
final readonly class LinkResult
{
    public const USER_LINKED = 'user_linked';

    public const COMPANY_LINKED = 'company_linked';

    public const EXPIRED = 'expired';

    public const WRONG_CHAT_TYPE = 'wrong_chat_type';

    public const NOT_ALLOWED = 'not_allowed';

    private function __construct(
        public string $status,
        public ?User $user = null,
        public ?Company $company = null,
    ) {}

    public static function userLinked(User $user): self
    {
        return new self(self::USER_LINKED, user: $user);
    }

    public static function companyLinked(Company $company, User $by): self
    {
        return new self(self::COMPANY_LINKED, user: $by, company: $company);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED);
    }

    public static function wrongChatType(): self
    {
        return new self(self::WRONG_CHAT_TYPE);
    }

    public static function notAllowed(): self
    {
        return new self(self::NOT_ALLOWED);
    }

    public function is(string $status): bool
    {
        return $this->status === $status;
    }
}
