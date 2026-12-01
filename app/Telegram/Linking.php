<?php

namespace App\Telegram;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\Role;
use App\Models\Company;
use App\Models\TelegramLinkCode;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\CompanyChatChanged;
use App\Notifications\TelegramUnlinked;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Привязка Telegram: личный чат человека и общий чат компании по одноразовому коду
 * (спецификация docs/superpowers/specs/2026-12-01-telegram-notifications-design.md § 2).
 * Код случайный, в базе — sha256; живёт `telegram.link_ttl_minutes`. Сообщений в Telegram
 * отсюда не уходит: ответы на /start — дело обработчика webhook.
 */
final class Linking
{
    /** Ссылка для личного чата: `https://t.me/<бот>?start=<код>`. Прежние неиспользованные коды человека гаснут. */
    public static function userLinkUrl(User $user): string
    {
        $code = self::issue('user_id', $user->id, $user);

        return self::botUrl().'?start='.$code;
    }

    /** Ссылка для общего чата: `?startgroup=<код>`. Выдаёт только тот, кто вправе вести чат компании. */
    public static function companyLinkUrl(User $by, Company $company): string
    {
        if (! OrgAccess::canManageCompanyChat($by, $company)) {
            throw new CrmForbidden(__('gshome.telegram.forbidden'));
        }

        $code = self::issue('company_id', $company->id, $by);

        return self::botUrl().'?startgroup='.$code;
    }

    /**
     * Принять `/start <код>`. $chat и $from — сырые объекты Telegram (chat.id, chat.type, chat.title,
     * from.id, from.username). Код расходуется только при успехе: чужой чат или не тот тип чата его не сжигают.
     *
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $from
     */
    public static function consume(string $code, array $chat, array $from): LinkResult
    {
        return DB::transaction(function () use ($code, $chat, $from): LinkResult {
            $row = TelegramLinkCode::query()
                ->where('code_hash', hash('sha256', $code))
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->used_at !== null || $row->expires_at->isPast()) {
                return LinkResult::expired();
            }

            $chatId = $chat['id'] ?? null;
            $chatType = $chat['type'] ?? null;
            if (! is_int($chatId) || ! is_string($chatType)) {
                return LinkResult::wrongChatType();
            }

            $result = $row->user_id !== null
                ? self::consumeUserCode($row, $chatId, $chatType, $from)
                : self::consumeCompanyCode($row, $chatId, $chatType, $chat, $from);

            if ($result->is(LinkResult::USER_LINKED) || $result->is(LinkResult::COMPANY_LINKED)) {
                $row->forceFill(['used_at' => now()])->save();
            }

            return $result;
        });
    }

    /** Снять личную привязку и погасить неиспользованные коды. Колокольчик — только если Telegram сам отказался (`chat_gone`). */
    public static function unlinkUser(User $user, string $reason, ?User $causer = null): void
    {
        $unlinked = DB::transaction(function () use ($user, $reason, $causer): bool {
            // Сначала замок на человека (как в consume), потом коды: одинаковый порядок — без взаимной блокировки.
            // Экземпляр у вызывающего мог устареть: смотрим в базу, а не на его поля.
            /** @var User|null $fresh */
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->first();
            self::killCodes('user_id', $user->id);
            if ($fresh === null || $fresh->telegram_chat_id === null) {
                return false;
            }

            $fresh->forceFill(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null])->save();
            Journal::record(Journal::TELEGRAM_UNLINKED, $fresh, ['reason' => $reason], $causer);

            if ($reason === 'chat_gone') {
                $user->notify(new TelegramUnlinked);
            }

            return true;
        });

        if ($unlinked) {
            $user->setRawAttributes(array_merge($user->getAttributes(), [
                'telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null,
            ]), true);
        }
    }

    /**
     * Снять привязку общего чата, колокольчик — владельцам компании. С `$onlyIfChatId` снимает,
     * только если у компании всё ещё этот чат: ответ «бот удалён» пришёл про старый чат, а компания уже перешла на новый.
     */
    public static function unlinkCompany(Company $company, string $reason, ?int $onlyIfChatId = null, ?User $causer = null): void
    {
        DB::transaction(function () use ($company, $reason, $onlyIfChatId, $causer): void {
            /** @var Company|null $fresh */
            $fresh = Company::query()->whereKey($company->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->telegram_chat_id === null) {
                return;
            }
            if ($onlyIfChatId !== null && $fresh->telegram_chat_id !== $onlyIfChatId) {
                return;
            }

            $title = $fresh->telegram_chat_title;
            $fresh->forceFill(['telegram_chat_id' => null, 'telegram_chat_title' => null])->save();
            $company->setRawAttributes($fresh->getAttributes(), true);

            Journal::record(Journal::COMPANY_CHAT_UNLINKED, $fresh, ['reason' => $reason, 'chat_title' => $title], $causer);
            self::notifyCompanyOwners($fresh, new CompanyChatChanged($fresh->name, $reason === 'chat_gone' ? CompanyChatChanged::GONE : CompanyChatChanged::UNLINKED, $title, $causer?->name));
        });
    }

    /** Группа стала супергруппой: у неё новый chat_id. */
    public static function migrateChat(int $old, int $new): void
    {
        DB::transaction(function () use ($old, $new): void {
            $company = Company::query()->where('telegram_chat_id', $old)->lockForUpdate()->first();
            if ($company === null || Company::query()->where('telegram_chat_id', $new)->exists()) {
                return;
            }

            $company->forceFill(['telegram_chat_id' => $new])->save();

            // Ждущие строки компании едут в новый чат; если событие там уже стоит (activity, chat) — дубль пропускаем.
            $pending = TelegramMessage::query()
                ->where('company_id', $company->id)
                ->where('chat_id', $old)
                ->where('status', TelegramMessage::PENDING)
                ->get();
            foreach ($pending as $message) {
                $duplicate = $message->activity_id !== null
                    && TelegramMessage::query()->where('activity_id', $message->activity_id)->where('chat_id', $new)->exists();
                if ($duplicate) {
                    $message->forceFill(['status' => TelegramMessage::SKIPPED])->save();
                } else {
                    $message->forceFill(['chat_id' => $new])->save();
                }
            }
        });
    }

    /** @param  array<string, mixed>  $from */
    private static function consumeUserCode(TelegramLinkCode $row, int $chatId, string $chatType, array $from): LinkResult
    {
        // Ссылка могла попасть в группу: личный код там не принимаем и не расходуем.
        if ($chatType !== 'private') {
            return LinkResult::wrongChatType();
        }

        /** @var User|null $user */
        $user = User::query()->whereKey($row->user_id)->lockForUpdate()->first();
        if ($user === null || ! $user->isWorking()) {
            return LinkResult::expired();
        }

        $other = User::query()->where('telegram_chat_id', $chatId)->whereKeyNot($user->id)->lockForUpdate()->first();
        if ($other !== null) {
            self::unlinkUser($other, 'moved', $user);
        }

        $username = $from['username'] ?? null;
        $user->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_username' => is_string($username) ? $username : null,
            'telegram_linked_at' => now(),
        ])->save();
        Journal::record(Journal::TELEGRAM_LINKED, $user, [], $user);

        return LinkResult::userLinked($user);
    }

    /**
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $from
     */
    private static function consumeCompanyCode(TelegramLinkCode $row, int $chatId, string $chatType, array $chat, array $from): LinkResult
    {
        if (! in_array($chatType, ['group', 'supergroup'], true)) {
            return LinkResult::wrongChatType();
        }

        // В чат уходят телефоны клиентов: код принимаем только от привязанного Telegram человека с правом на чат.
        $fromId = $from['id'] ?? null;
        $manager = is_int($fromId) ? User::query()->where('telegram_chat_id', $fromId)->first() : null;
        /** @var Company|null $company */
        $company = Company::query()->whereKey($row->company_id)->lockForUpdate()->first();
        if ($company === null || $manager === null || ! OrgAccess::canManageCompanyChat($manager, $company)) {
            return LinkResult::notAllowed();
        }

        $other = Company::query()->where('telegram_chat_id', $chatId)->whereKeyNot($company->id)->lockForUpdate()->first();
        if ($other !== null) {
            self::unlinkCompany($other, 'moved', $chatId, $manager);
        }

        $rawTitle = $chat['title'] ?? null;
        $title = is_string($rawTitle) && $rawTitle !== '' ? Str::limit($rawTitle, 250, '') : null;
        $company->forceFill(['telegram_chat_id' => $chatId, 'telegram_chat_title' => $title])->save();
        Journal::record(Journal::COMPANY_CHAT_LINKED, $company, ['chat_title' => $title], $manager);
        self::notifyCompanyOwners($company, new CompanyChatChanged($company->name, CompanyChatChanged::LINKED, $title, $manager->name));

        return LinkResult::companyLinked($company, $manager);
    }

    /** Выдать код: прежние неиспользованные коды той же цели гаснут, в базу идёт хеш. */
    private static function issue(string $column, int $targetId, User $createdBy): string
    {
        $code = Str::random(32);

        DB::transaction(function () use ($code, $column, $targetId, $createdBy): void {
            self::killCodes($column, $targetId);

            TelegramLinkCode::query()->create([
                'code_hash' => hash('sha256', $code),
                $column => $targetId,
                'created_by' => $createdBy->id,
                'expires_at' => now()->addMinutes((int) config('telegram.link_ttl_minutes')),
            ]);
        });

        return $code;
    }

    private static function killCodes(string $column, int $targetId): void
    {
        TelegramLinkCode::query()
            ->where($column, $targetId)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]);
    }

    private static function notifyCompanyOwners(Company $company, CompanyChatChanged $notification): void
    {
        User::query()
            ->where('company_id', $company->id)
            ->where('role', Role::CompanyOwner)
            ->where('status', 'active')
            ->get()
            ->each(fn (User $owner) => $owner->notify($notification));
    }

    private static function botUrl(): string
    {
        $username = ltrim((string) config('telegram.username'), '@');
        if ($username === '') {
            throw new CrmForbidden(__('gshome.telegram.not_configured'));
        }

        return 'https://t.me/'.$username;
    }
}
