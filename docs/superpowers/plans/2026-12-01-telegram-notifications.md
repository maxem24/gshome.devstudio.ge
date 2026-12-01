# Уведомления в Telegram — план реализации

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** бот GS Home пишет в общий чат каждой компании (встречи по шаблону агентства, движение
сделок, конец аренды), шлёт сотрудникам личные уведомления (назначение, напоминания за 24 и 2 часа,
просьба внести итог кнопками) и за 30 дней предупреждает о конце договора аренды.

**Architecture:** свой модуль `App\Telegram` (клиент Bot API, webhook/poll, привязка по одноразовым
кодам, одна служба доставки). Общий чат питается из `Journal::record` после коммита; личные — канал
`telegram` в Laravel Notifications рядом с колокольчиком; всё по времени — команда
`crm:notifications`. Сервисы CRM о Telegram не знают. Очередь несёт только id строки
`telegram_messages`; текст собирается в момент отправки, адресат перепроверяется там же.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, PostgreSQL 17, Redis + Horizon, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-01-telegram-notifications-design.md` — читать вместе с планом.
Ревью плана (Fable, 01.12.2026) учтено в этой версии.

## Три PR

| PR | задачи | от чего зависит |
|---|---|---|
| A. Итоги показа | 1 | слитый PR #24 |
| B. Telegram | 2–9 | A |
| C. Договор аренды | 10a, 10b | B (10a можно параллельно с B) |

Ветки — **после слияния PR #24 `feat/portal-publishing`** в `main`: план правит `config/horizon.php`,
`Journal.php`, `lang/*/gshome.php` в том виде, какой они имеют в PR #24 (в `main` их ещё нет).

## Global Constraints

- Права — только через `App\Access\OrgAccess` (новые методы там же, никаких проверок роли в ресурсах). Кнопка — не защита.
- Журнал — только `App\Crm\Journal::record`, `causer` из webhook и команд — явно. Журнал не правится. Ничего не удаляется (кроме кодов привязки).
- Время: `config('crm.timezone')` (`Asia/Tbilisi`), в базе `timestamptz`.
- **Все dispatch — `->afterCommit()`** (в `config/queue.php` `after_commit => false`; образец — `app/Portals/Publications.php:310`).
- **Сбой Telegram/Redis не ломает действие CRM:** каждая точка входа в модуль (`CompanyFeed::queue`, `TelegramChannel::send`, цикл `crm:notifications`) — `try/catch (Throwable)` + `report()`.
- Токен бота — только внутри `TelegramClient`; ни одно исключение наружу не несёт URL, тело ответа или текст сообщения. Текст с телефонами не лежит в Redis, Horizon, `failed_jobs`, логах, Bugsnag.
- Человек «может получать» = `User::canAccessPanel()`-условия (активен, компания не в архиве) — одна проверка `User::canReceiveTelegram()`; компания «может получать» = не в архиве и чат привязан.
- Бот не настроен (`TELEGRAM_BOT_TOKEN` пуст) — канал молча выключен; тесты без сети (`Http::fake`).
- Подписи — `lang/{ru,en,ka}`; грузинские машинные, пометить в `02_Решения.md`.
- Тесты — `docker compose run --rm test composer test --filter …`, анализ — `docker compose exec app composer analyse` после каждой задачи.
- Константы: напоминания за 24 ч и 2 ч от момента, когда время показа назначено; «окончание» = начало + 60 мин; просьба об итоге — через 60 мин после начала, затем раз в день с 10:00; ночью (22:00–08:00) первая просьба не создаётся — придёт в 08:00 (и колокольчик тоже); конец аренды — за 30 дней, раз в день с 10:00; код привязки — 15 мин.

## Review Focus

1. Двойное нажатие кнопки итога / итог внесён в панели — второй ответ «итог уже внесён», одна запись `viewing.outcome` (Task 8).
2. Сообщение поставлено, затем пароль сменили / человека заблокировали / чат отвязали — оно не уходит; старый код привязки мёртв (Task 3, Task 4).
3. Группа стала супергруппой — chat_id обновлён, сообщение доставлено (Task 4).
4. Real Estate недоступен при посте о встрече — пост уходит без адреса и телефона, не теряется (Task 9).
5. Повторная постановка не дублирует пост (unique `(activity_id, chat_id)`). Таймаут после принятого Telegram запроса может дать дубль — **принятый риск**, записать в `17_Telegram.md` (Task 4).
6. Сбой Telegram или Redis не ломает назначение показа и не обрывает `crm:notifications` (Task 4, Task 7).
7. Демо-заливка ничего не шлёт ни в чат, ни лично (Task 7, Task 9).
8. Пустой секрет webhook — 403; токен не попадает ни в одно исключение (Task 2, Task 5).
9. Показ перенесли на «через 3 часа» — напоминания «за 24 часа» нет (Task 7).
10. Компания в архиве — ни чат, ни её люди ничего не получают, кнопки не работают (Task 3, Task 8).

---

### Task 0: Окружение и ветка

- [ ] **Step 1:** `bin/preflight.sh` — зелёное. Нет — сообщить пользователю, не чинить.
- [ ] **Step 2:** Убедиться, что PR #24 слит в `main`. Нет — остановиться и спросить пользователя.
- [ ] **Step 3:** Ветка `feat/viewing-outcomes` от `main`; перенести туда незакоммиченные спеку и план, коммит `docs: telegram notifications spec and plan`.
- [ ] **Step 4:** Попросить пользователя создать у @BotFather локального бота (для ручной проверки в Task 6–9) и прод-бота (для деплоя). Тестам токен не нужен.

### Task 1: Итоги показа — новый список (PR A)

**Files:** Modify `app/Enums/ViewingOutcome.php`, `lang/{ru,en,ka}/gshome.php` (`crm.viewing_outcome.*`), `app/Crm/AgentReport.php:41`; Create `database/migrations/2026_12_01_100000_rename_viewing_outcomes.php`; Test `tests/Feature/Crm/ViewingOutcomeMigrationTest.php`, `tests/Feature/Crm/AgentReportTest.php`.

**Interfaces — Produces:** `ViewingOutcome::{Success='success', Disliked='disliked', AnotherMeeting='another_meeting', Negotiating='negotiating', NoShow='no_show', Cancelled='cancelled'}`; `ViewingOutcome::held(): bool` (false для `NoShow`, `Cancelled`); `ViewingOutcome::heldValues(): list<string>`.

- [ ] **Step 1: Тесты.** `test_migration_maps_old_outcomes`: `confirmed, failed, follow_up, unreachable, negotiating` → `success, disliked, another_meeting, no_show, negotiating`; `down()` — обратно, `cancelled` → `failed`. `test_report_does_not_count_no_show_and_cancelled_as_held` (`success`, `no_show`, `cancelled` → проведено 1).
- [ ] **Step 2:** FAIL.
- [ ] **Step 3:** Enum; миграция — `UPDATE viewings SET outcome = CASE …` (CHECK на колонке нет); `AgentReport` — `whereIn('viewings.outcome', ViewingOutcome::heldValues())`; подписи новых ключей, старые ключи оставить для истории. Поиск старых case в тестах и `CrmDemo` — заменить.
- [ ] **Step 4:** `tests/Feature/Crm` целиком + analyse — PASS.
- [ ] **Step 5:** Commit `feat(crm): new viewing outcomes`. PR A.

### Task 2: Клиент Bot API и конфиг (PR B)

**Files:** Create `config/telegram.php`, `app/Telegram/TelegramClient.php`, `app/Telegram/TelegramError.php`, `app/Telegram/OutgoingMessage.php`; Modify `.env.example`; Test `tests/Unit/Telegram/TelegramClientTest.php`.

**Interfaces — Produces:**
- `config('telegram')`: `token`, `username`, `webhook_secret`, `company_events` (list), `viewing_length_minutes`=60, `lease_notice_days`=30, `quiet_hours`=['from'=>'22:00','to'=>'08:00'], `link_ttl_minutes`=15, `send_retry_minutes`=60.
- `TelegramClient::enabled(): bool`; `sendMessage(int $chatId, OutgoingMessage $m): int`; `editMessageText(int $chatId, int $messageId, OutgoingMessage $m): void`; `answerCallbackQuery(string $id, string $text, bool $alert = false): void`; `setWebhook(string $url, string $secret, array $allowedUpdates): void`; `getUpdates(int $offset, int $timeout): array`.
- `OutgoingMessage(string $html, ?array $inlineKeyboard = null)` readonly; `parse_mode=HTML`, превью ссылок выключено.
- `TelegramError extends RuntimeException`: `kind ∈ {rate_limited, chat_gone, migrated, bad_request, network, other}`, `retryAfter: ?int`, `newChatId: ?int`. 429 → `rate_limited`; 403, 400 «chat not found» → `chat_gone`; 400 с `parameters.migrate_to_chat_id` → `migrated`; прочие 400 → `bad_request`; `ConnectionException`/таймаут → `network`. **Все исключения HTTP-клиента ловятся внутри и перебрасываются как `TelegramError` без `previous`, сообщение — только метод и код, без URL.**

- [ ] **Step 1: Тесты** (`Http::fake`): `test_send_returns_message_id`; `test_429_is_rate_limited_with_retry_after` (7); `test_403_is_chat_gone`; `test_migrate_has_new_chat_id` (-1001234); `test_other_400_is_bad_request`; `test_connection_failure_is_network_without_token` (`Http::fake` бросает `ConnectionException` с URL → сообщение и `getPrevious()` без токена); `test_disabled_without_token`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация (`Http::timeout(10)`). **Step 4:** PASS + analyse.
- [ ] **Step 5:** Commit `feat(telegram): Bot API client`.

### Task 3: Привязка — данные, коды, права

**Files:** Create migration `2026_12_01_110000_add_telegram_links.php`, `app/Models/TelegramLinkCode.php`, `app/Telegram/Linking.php`, `app/Telegram/LinkResult.php`, `app/Notifications/CompanyChatChanged.php`, `app/Notifications/TelegramUnlinked.php`; Modify `app/Models/User.php`, `app/Models/Company.php`, `app/Access/OrgAccess.php`, `app/Org/UserLifecycle.php`, `app/Crm/Journal.php`; Test `tests/Feature/Telegram/LinkingTest.php`, `tests/Feature/Access/OrgAccessTest.php`.

**Data:** `users`: `telegram_chat_id` bigint null unique, `telegram_username` null, `telegram_linked_at` null. `companies`: `telegram_chat_id` bigint null unique, `telegram_chat_title` null, `telegram_locale` string(2) default `'ka'`. `telegram_link_codes`: `code_hash` char(64) unique, `user_id` FK null, `company_id` FK null, `created_by` FK, `expires_at`, `used_at` null; CHECK ровно одно из user_id/company_id.

**Interfaces — Produces:**
- `OrgAccess::canManageCompanyChat(User $by, Company $c): bool` — `Owner` всегда, `CompanyOwner` для своей; `$by` может войти в панель.
- `OrgAccess::canUnlinkTelegramOf(User $by, User $target): bool` — сам себе; `Owner` — всем.
- `User::canReceiveTelegram(): bool` — привязан и выполняются условия `canAccessPanel` (активен, компания не в архиве). `User::routeNotificationForTelegram(): ?int` через неё.
- `Company::canReceiveTelegram(): bool` — чат привязан, `archived_at` null.
- `Linking::userLinkUrl(User $u): string` (`https://t.me/{username}?start={code}`) — гасит прежние неиспользованные коды человека; `Linking::companyLinkUrl(User $by, Company $c): string` (`?startgroup={code}`), без права — `CrmForbidden`.
- `Linking::consume(string $code, array $chat, array $from): LinkResult` (`UserLinked|CompanyLinked|Expired|WrongChatType|NotAllowed`). Код пользователя — только `private`. Код компании — только `group|supergroup` **и только если `from.id` — привязанный Telegram человека, у которого сейчас `canManageCompanyChat`** (иначе `NotAllowed`, подсказка «сначала привяжите личный Telegram»). Одноразовость — `lockForUpdate` + `used_at`. Тот же chat_id у другого пользователя — его привязка снимается.
- При привязке/смене чата компании — колокольчик `CompanyChatChanged` всем владельцам компании (название группы, кто привязал); название видно на странице компании.
- `Linking::unlinkUser(User $u, string $reason): void` — снимает привязку и гасит коды; при `reason='chat_gone'` — колокольчик `TelegramUnlinked`. `Linking::unlinkCompany(Company $c, string $reason, ?int $onlyIfChatId = null)` — снимает, только если текущий chat_id совпадает с `$onlyIfChatId` (защита от гонки с миграцией), колокольчик владельцам. `Linking::migrateChat(int $old, int $new): void`.
- Журнал (не лента): `telegram.linked`, `telegram.unlinked`, `company_chat.linked`, `company_chat.unlinked`; `causer` явно.
- `UserLifecycle::changePassword|block|archive` → `Linking::unlinkUser`.

- [ ] **Step 1: Тесты:** `test_user_code_links_private_chat`; `test_code_is_single_use`; `test_code_expires_after_15_minutes`; `test_user_code_rejected_in_group`; `test_new_code_kills_old_code`; `test_pending_code_dies_on_password_change`; `test_same_chat_moves_to_new_account`; `test_company_code_requires_linked_manager` (код выдал владелец компании, `/start` прислал непривязанный → `NotAllowed`); `test_company_link_notifies_company_owners`; `test_agent_cannot_get_company_link`; `test_change_password_block_archive_unlink`; `test_archived_company_people_cannot_receive`; `test_unlink_company_ignores_stale_chat_id`; `test_migrate_chat_updates_company`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация (`Str::random(32)`, в базе `sha256`). **Step 4:** PASS + analyse.
- [ ] **Step 5:** Commit `feat(telegram): link personal accounts and company chats`.

### Task 4: Доставка — одна служба, очередь, учёт

**Files:** Create migration `2026_12_01_120000_create_telegram_messages.php`, `app/Models/TelegramMessage.php`, `app/Telegram/Delivery.php`, `app/Jobs/DeliverTelegramMessage.php`, `app/Notifications/Channels/TelegramChannel.php`, `app/Telegram/Contracts/ToTelegram.php`; Modify `config/horizon.php`, `AppServiceProvider`; Test `tests/Feature/Telegram/DeliveryTest.php`.

**Data:** `telegram_messages`: `kind` (`personal|company|test`), `user_id` FK null, `company_id` FK null, `chat_id` bigint (на момент постановки), `notification_type` null, `notification_payload` jsonb null (id моделей для пересборки, **без текста**), `activity_id` FK null, `message_id` bigint null, `status` (`pending|sent|failed|skipped`), `error` null, `api_failures` smallint default 0, `sent_at` null; unique `(activity_id, chat_id)`.

**Interfaces — Produces:**
- `interface ToTelegram { public function toTelegram(User $notifiable): ?OutgoingMessage; public static function fromTelegramPayload(array $payload): ?static; public function telegramPayload(): array; }` — `null` из `toTelegram`/`fromTelegramPayload` = больше не актуально → `skipped`.
- `TelegramChannel::send(User $n, Notification&ToTelegram $notification): void` — `$n->canReceiveTelegram()` и `TelegramClient::enabled()` и не `Telegram::muted()`; в `DB::afterCommit` создаёт строку `personal` и `DeliverTelegramMessage::dispatch($id)->afterCommit()`. Ошибки — `report()`, наружу не идут.
- `Delivery::deliver(TelegramMessage $row, callable $render): void` — `$render(): ?OutgoingMessage`. Перед отправкой: `sent` → выход; адресат перечитан (`personal`: `user->canReceiveTelegram()` и `user->telegram_chat_id === row.chat_id`; `company`: `company->canReceiveTelegram()` и тот же chat_id) — иначе `skipped`; текст `null` → `skipped`. Ошибки: `rate_limited` → `release(retryAfter)`; `migrated` → `Linking::migrateChat`, обновить `row.chat_id`, `release(1)`; `chat_gone` → `unlinkUser`/`unlinkCompany(…, onlyIfChatId: row.chat_id)`, `failed`; `bad_request` → `failed` без повтора; `network`/`other` → исключение (повтор).
- `DeliverTelegramMessage(int $rowId)` — очередь `telegram`, `retryUntil()` = now + `send_retry_minutes`, `maxExceptions` = 3; рендер: `personal` — `notification_type::fromTelegramPayload(payload)->toTelegram(user)`; `company` — `CompanyMessage::render(row)` (Task 9); `test` — текст `chat.test`.
- `Telegram::muted(callable $fn): mixed`, `Telegram::isMuted(): bool` — один выключатель для канала и ленты, проверяется в момент постановки.
- Horizon: `supervisor-telegram` (queue `telegram`, `maxProcesses` 1) в `defaults`, `production`, `local`, рядом с `supervisor-portals`.

- [ ] **Step 1: Тесты:** `test_sent_row_not_sent_again`; `test_rate_limit_releases_with_retry_after`; `test_migrated_chat_updates_and_retries`; `test_chat_gone_unlinks_and_fails`; `test_bad_request_fails_without_retry`; `test_delayed_message_not_sent_after_password_change`; `test_company_message_skipped_after_chat_relinked`; `test_payload_has_no_message_text` (assert в jsonb и в сериализованной задаче нет html); `test_channel_failure_does_not_throw` (Redis/Queue бросает → `report`, без исключения); `test_muted_creates_nothing`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse. Проверить, что `afterCommit` работает под `RefreshDatabase`; если нет — тестам доставки `DatabaseTruncation`.
- [ ] **Step 5:** Commit `feat(telegram): delivery service`.

### Task 5: Входящие — webhook, poll, обработчик

**Files:** Create `app/Http/Controllers/TelegramWebhookController.php`, `app/Telegram/UpdateHandler.php`, `app/Console/Commands/TelegramPoll.php` (`telegram:poll`), `app/Console/Commands/TelegramSetWebhook.php` (`telegram:webhook`); Modify `routes/web.php`, `bootstrap/app.php` (CSRF-исключение), Bugsnag — не прикладывать тело запроса для маршрута webhook; Test `tests/Feature/Telegram/WebhookTest.php`.

**Interfaces — Produces:**
- `POST /telegram/webhook` (`telegram.webhook`): пустой `webhook_secret` → 403 всегда; `hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))`; дальше `UpdateHandler::handle(array $update)`, ответ 200 всегда, ошибки — `report()`.
- Повтор `update_id` — `Cache::add("tg:update:{id}", 1, 86400)`.
- Обработка: `/start <code>` и `/start@{username} <code>` → `Linking::consume`; `/start` без кода в private → подсказка «получите ссылку в системе»; `/stop` в private → `unlinkUser`; `my_chat_member` со статусом `left|kicked`: `private` → `unlinkUser` по chat_id, `group|supergroup` → `unlinkCompany(onlyIfChatId)`; `migrate_to_chat_id` → `migrateChat`; `callback_query` → `OutcomeCallback` (Task 8); всё прочее (обычные сообщения группы) — игнор без записи.
- `telegram:webhook` — отказ без секрета (секрет 1–256 символов `A-Za-z0-9_-`); `setWebhook(route('telegram.webhook'), secret, ['message','callback_query','my_chat_member'])`. `telegram:poll [--once]` — `getUpdates` → `UpdateHandler`.

- [ ] **Step 1: Тесты:** `test_wrong_or_missing_secret_is_403`; `test_empty_configured_secret_is_403`; `test_start_with_code_links_user`; `test_start_without_code_hints`; `test_duplicate_update_ignored`; `test_private_kicked_unlinks_user`; `test_group_kicked_unlinks_company`; `test_group_text_ignored`; `test_garbage_update_is_200`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse. Ручная проверка с локальным ботом: превращение группы в супергруппу (приходит ли `my_chat_member: left` по старому id — записать в `17_Telegram.md`).
- [ ] **Step 5:** Commit `feat(telegram): webhook and polling`.

### Task 6: Панель — привязка, статус, баннер

**Files:** Create `app/Filament/Pages/MyTelegram.php` (+ view), `app/Filament/Widgets/TelegramLinkBanner.php`; Modify панель-провайдер (`userMenuItems` — «Telegram»), `app/Filament/Resources/Companies/…` (действия «Привязать общий чат», «Тестовое сообщение», «Отвязать», поле `telegram_locale`, показ `telegram_chat_title`), список людей (колонка «Telegram», действие «Отвязать»), `lang/*/gshome.php`; Test `tests/Feature/Filament/TelegramPagesTest.php`.

- Действия компании и «Отвязать» у человека проверяют на сервере `OrgAccess::canManageCompanyChat` / `canUnlinkTelegramOf`. «Тестовое сообщение» — строка `test` + `DeliverTelegramMessage`.
- Баннер — пользователю без привязки, когда `TelegramClient::enabled()`.

- [ ] **Step 1: Тесты (Livewire):** `test_user_gets_link_on_my_telegram`; `test_agent_cannot_run_company_link_action`; `test_agent_cannot_unlink_other`; `test_company_owner_sends_test_message`; `test_banner_hidden_when_linked`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse; ручная проверка на `http://gshome.localhost:8088` с `telegram:poll`.
- [ ] **Step 5:** Commit `feat(telegram): panel linking`.

### Task 7a: `crm:notifications` — новые правила времени (только колокольчик)

**Files:** Create migration `2026_12_01_125000_add_scheduled_set_at_to_viewings.php`, `app/Notifications/ViewingOutcomeRequest.php`, `app/Console/Commands/SendCrmNotifications.php` (`crm:notifications`); Delete `app/Console/Commands/SendViewingReminders.php`; Modify `app/Notifications/ViewingReminder.php` (kinds), `app/Crm/Viewings.php` (`schedule`, `reschedule` ставят `scheduled_set_at = now()`), `app/Crm/CrmDemo.php:348` (вид `overdue` → `ViewingOutcomeRequest`), `routes/console.php`, `lang/*/gshome.php` (`crm.reminders.before_24h|before_2h|outcome`); Test `tests/Feature/Crm/ViewingRemindersTest.php` (переписать).

**Interfaces — Produces:** `ViewingReminder::BEFORE_24H='before_24h'`, `BEFORE_2H='before_2h'`; `ViewingOutcomeRequest(Viewing $viewing)`; `viewings.scheduled_set_at` timestamptz (backfill = `created_at`).

Правила (`$at` — начало, `$set` — `scheduled_set_at`; отметки в `viewing_reminders`):
- `before_24h`: `$at − 24h ≤ now < $at − 2h` и `$set ≤ $at − 24h`; `sent_on` = дата показа.
- `before_2h`: `$at − 2h ≤ now < $at` и `$set ≤ $at − 2h`; `sent_on` = дата показа.
- `outcome`: `now ≥ $at + 60 мин`, не в тихие часы (22:00–08:00), и (отметок `outcome` нет или последняя не сегодня и `now ≥ 10:00`); `sent_on` = сегодня. Только открытая сделка, `outcome IS NULL`, агент `canAccessPanel`.
- Каждый показ — в своём `try/catch` + `report()`: сбой одного не обрывает цикл.

- [ ] **Step 1: Тесты:** `test_24h_and_2h_reminders_once_each`; `test_no_24h_when_scheduled_closer`; `test_no_24h_reminder_after_reschedule_closer`; `test_outcome_request_after_hour_then_daily_from_10`; `test_outcome_request_not_created_at_night_comes_at_08`; `test_missed_tick_still_sends_after_10`; сохранить старые случаи: `test_closed_deal_and_archived_skipped`, `test_blocked_agent_no_claim_row`, `test_recipient_after_pin_transfer`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse.
- [ ] **Step 5:** Commit `feat(crm): reminders 24h/2h and outcome request`.

### Task 7b: Личные сообщения в Telegram

**Files:** Create `app/Notifications/ViewingScheduled.php`, `lang/{ru,en,ka}/telegram.php`; Modify `ViewingReminder.php`, `ViewingOutcomeRequest.php`, `TaskAssigned.php`, `ObjectClosed.php` (все — `implements ToTelegram`, `via()` + `TelegramChannel::class` при `canReceiveTelegram()`), `app/Crm/Viewings.php` (`schedule`/`reschedule` — `ViewingScheduled` агенту сделки и партнёру, кроме `$by`, после коммита), `app/Crm/CrmDemo.php` (вся заливка — в `Telegram::muted`); Test `tests/Feature/Telegram/PersonalNotificationsTest.php`.

**Interfaces:**
- Consumes: `ToTelegram`, `TelegramChannel`, `Telegram::muted` (Task 4).
- `ViewingScheduled(Viewing $viewing, ?CarbonInterface $from)` (`$from` ≠ null — перенос).
- Текст личных: объект (`ListingObject::$title`, `#listing_id`), время, ссылка на сделку; **без имени и телефона клиента**.
- `ViewingOutcomeRequest::fromTelegramPayload` возвращает `null`, если итог уже внесён или сделка закрыта (отложенная просьба не придёт с кнопками зря). Кнопки — по одной в ряд, `callback_data = "vo:{viewing_id}:{outcome}"`.

- [ ] **Step 1: Тесты:** `test_scheduled_notifies_agent_and_partner_not_author`; `test_personal_message_has_no_client_phone_or_name`; `test_unlinked_user_gets_only_bell`; `test_outcome_request_skipped_if_outcome_set_before_delivery`; `test_demo_sends_no_personal_telegram`; `test_telegram_failure_does_not_break_viewing` (канал бросает → показ сохранён, ответ панели без 500).
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse; `docker compose restart horizon`.
- [ ] **Step 5:** Commit `feat(notifications): personal Telegram messages`.

### Task 8: Кнопки итога

**Files:** Create `app/Telegram/OutcomeCallback.php`, `app/Crm/Exceptions/DealClosed.php` (`extends CrmForbidden`); Modify `app/Crm/Deals.php` (`lockOpen` бросает `DealClosed`, когда сделка не открыта), `app/Telegram/UpdateHandler.php`; Test `tests/Feature/Telegram/OutcomeCallbackTest.php`.

**Interfaces:** `OutcomeCallback::handle(array $callbackQuery): void`:
1. Разбор `vo:{id}:{outcome}`, неизвестное → `answerCallbackQuery('unknown')`.
2. Пользователь по `from.id` = `telegram_chat_id`, `canReceiveTelegram()`; нет → `outcome.not_linked`.
3. В транзакции: показ `lockForUpdate`; `outcome` не null → `outcome.already` (запрет только здесь — в панели итог по-прежнему можно исправить); иначе `Viewings::recordOutcome`. `DealClosed` → `outcome.deal_closed`; `CrmForbidden` → `outcome.forbidden`.
4. Успех → `editMessageText` без кнопок «Итог: X» (+ ссылка «Назначить» для `AnotherMeeting`). Ошибки `answerCallbackQuery`/`editMessageText` глотаются с `report()`.

- [ ] **Step 1: Тесты:** `test_button_records_outcome_and_journals_once`; `test_second_press_says_already`; `test_panel_then_button_says_already`; `test_panel_can_still_correct_outcome`; `test_not_deal_manager_is_forbidden`; `test_closed_deal_says_closed_not_500`; `test_archived_company_user_cannot_press`; `test_unknown_payload_ignored`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse; `tests/Feature/Crm` — PASS (`DealClosed` — подкласс, старые ожидания `CrmForbidden` проходят).
- [ ] **Step 5:** Commit `feat(telegram): outcome buttons`.

### Task 9: Общий чат компании

**Files:** Create `app/Telegram/CompanyFeed.php`, `app/Telegram/Messages/CompanyMessage.php`, `app/Telegram/Messages/ViewingCard.php`; Modify `app/Crm/Journal.php` (после записи: `$at === null` и не `Telegram::isMuted()` → `DB::afterCommit(fn () => CompanyFeed::queue($activity))`, всё в `try/catch` + `report`), `config/telegram.php`, `lang/*/telegram.php`; Test `tests/Feature/Telegram/CompanyFeedTest.php`.

**Interfaces:**
- `CompanyFeed::queue(Activity $a): void` — событие в `config('telegram.company_events')` (старт: `deal.opened, deal.stage_changed, deal.won, deal.lost, viewing.scheduled, viewing.rescheduled, viewing.outcome`) → для каждой компании из `recipients()` с `canReceiveTelegram()`: `insertOrIgnore` строки `company` и `DeliverTelegramMessage::dispatch($id)->afterCommit()`.
- `CompanyFeed::recipients(Deal $deal): Collection<Company>` — компания агента сделки + компания партнёра, если другая.
- `CompanyMessage::render(TelegramMessage $row): ?OutgoingMessage` — по `activity.event`; `null`, если субъект исчез.
- `ViewingCard::render(Viewing $v, Company $c, ?CarbonInterface $from): ?string` — строки `მეპ/კლი/მის/დრო/თან/+ имя` (спека § 3). Адрес и `contactPhoneE164` — `RealEstateClient::listing()` под `App::setLocale($c->telegram_locale)`; 404/маска → строку пропустить; сеть/5xx → `row.api_failures++` и исключение (повтор), при `api_failures ≥ 3` — без строк API. `თან` = `price/partner_share` при партнёре. Подписи полей — грузинские всегда; остальное — `telegram_locale`. Всё пользовательское — `e()`. Свободный текст не выводится.

- [ ] **Step 1: Тесты:** `test_viewing_posts_card_with_phones`; `test_partner_other_company_posts_to_both`; `test_partner_line_price_slash_share` (`1200/300`); `test_rollback_posts_nothing`; `test_demo_and_backdated_post_nothing`; `test_pin_events_not_posted`; `test_real_estate_down_posts_without_address_after_3_failures`; `test_listing_404_posts_without_address_no_retry`; `test_html_in_names_escaped`; `test_archived_company_gets_nothing`; `test_feed_failure_does_not_break_action`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse.
- [ ] **Step 5:** Commit `feat(telegram): company chat feed`. Документация модуля — `docs/GSHome/17_Telegram.md` (бот, переменные, webhook/poll, привязка, где что, принятый риск дубля при таймауте, поведение миграции группы), строки в `02_Решения.md`, `11_CRM_альфа.md`, `10_Модули_системы.md` (закрыть 4 вопроса), `06_Развертывание.md` (`.env`, `telegram:webhook`, Horizon), `00_Навигатор.md`, `CLAUDE.md`. Commit `docs: Telegram`. PR B (Task 12).

### Task 10a: Даты договора аренды (PR C, от Telegram не зависит)

**Files:** Create migration `2026_12_01_130000_add_lease_dates_to_deals.php`, `app/Crm/Lease.php`; Modify `app/Crm/Deals.php` (`win`, `updateLease`), `app/Crm/Journal.php` (`DEAL_LEASE_CHANGED`), `app/Filament/Resources/Deals/Pages/ViewDeal.php`, `app/Crm/Agenda.php` + `MyAgenda`, `app/Crm/CrmDemo.php` (`rentCase`), тесты с выигрышем аренды (`DealIntakeTest`, `RefusalMessagesTest`, `DealPartnerTest`, `PinsTest`, `DealsTest`, `AgentReportTest`, `ViewingsTest` — найти `->win(` по аренде); Test `tests/Feature/Crm/LeaseTest.php`.

**Data:** `deals.lease_starts_on`, `lease_ends_on`, `lease_notice_for` (date null); CHECK `lease_ends_on > lease_starts_on`; CHECK оба null или оба заданы.

**Interfaces — Produces:**
- `Lease::fromTerm(CarbonImmutable $start, string $term, ?CarbonImmutable $customEnd): Lease` (`6m`, `1y`, `other` + обязательный `$customEnd`); `startsOn`, `endsOn`.
- `Deals::win(…, ?string $partnerShare = null, ?Lease $lease = null)` — аренда: `$lease` обязателен; продажа: null.
- `Deals::updateLease(Deal $deal, Lease $lease, User $by): void` — `won`, аренда; агент сделки или `OrgAccess::canSee($by, $deal->agent)`; журнал «было → стало».
- Agenda: строка «Укажите срок договора» по выигранным арендам агента без дат.

- [ ] **Step 1: Тесты:** `test_rent_win_requires_lease`; `test_sale_win_rejects_lease`; `test_term_6m_1y_other`; `test_check_constraints`; `test_update_lease_by_agent_and_lead_only`; `test_won_rent_without_dates_in_agenda`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация; поправить старые вызовы `win`. **Step 4:** `tests/Feature/Crm` целиком + analyse — PASS.
- [ ] **Step 5:** Commit `feat(crm): lease dates on rent deals`.

### Task 10b: Уведомление о конце аренды (после PR B)

**Files:** Create `app/Notifications/LeaseExpiring.php`; Modify `app/Crm/Tasks.php` (`createSystem`), `app/Crm/Deals.php` (`leaseRecipients`), `app/Crm/Journal.php` (`LEASE_EXPIRING`), `app/Console/Commands/SendCrmNotifications.php`, `config/telegram.php` (`company_events` + `lease.expiring`), `app/Telegram/Messages/CompanyMessage.php`; Test `tests/Feature/Crm/LeaseExpiryTest.php`.

**Interfaces:**
- `Tasks::createSystem(User $assignee, string $body, ?CarbonInterface $due, string $source): Task` — автор = исполнитель, без `canActFor`, в журнал `task.created` со свойством `source`.
- `Deals::leaseRecipients(Deal $deal): Collection<User>` — агент и партнёр (если `canAccessPanel`), тимлид каждого (`team_lead_id`), у кого тимлида нет или он неактивен — активные `CompanyOwner` компании; без повторов.
- Исполнитель задачи: агент; неактивен → его тимлид; нет → владелец компании.
- Команда: если `now ≥ 10:00` — сделки `won`, аренда, `today ≤ lease_ends_on ≤ today + 30`, `lease_notice_for IS DISTINCT FROM lease_ends_on`; на каждую — транзакция: `lockForUpdate`, `lease_notice_for = lease_ends_on`, `Journal::record(LEASE_EXPIRING, $deal, …, causer: null)`, `Tasks::createSystem(…, source: 'lease')`, `LeaseExpiring` получателям (`afterCommit`). Каждая сделка — свой `try/catch`.
- Общий чат: `lease.expiring` по шаблону с телефонами обеих сторон.

- [ ] **Step 1: Тесты:** `test_notice_once_30_days_before`; `test_changed_end_date_notifies_again_once`; `test_recipients_leads_or_company_owner`; `test_inactive_agent_task_goes_to_lead_then_owner`; `test_task_author_is_assignee_with_source_lease`; `test_lease_expiring_posted_to_company_chat`; `test_runs_after_missed_10am_tick`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + analyse.
- [ ] **Step 5:** Commit `feat(crm): 30-day lease expiry notice`. Документация: раздел в `17_Telegram.md` и `11_CRM_альфа.md`.

### Task 12: Сдача каждого PR

- [ ] **Step 1:** `mcp__phpstorm__get_file_problems` по каждому изменённому PHP-файлу — исправить.
- [ ] **Step 2:** `bin/ship.sh` — зелёный.
- [ ] **Step 3 (PR B, C):** ручная проверка с локальным ботом и `telegram:poll`: привязка аккаунта и группы, тестовое сообщение, показ → пост и личное, кнопка итога, `crm:notifications` с подставленным временем.
- [ ] **Step 4:** `bin/ship.sh --pr "<заголовок>"`. Деплой — после слияния, с прод-ботом, `php artisan telegram:webhook`, перезапуск Horizon.
