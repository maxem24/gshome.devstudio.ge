# Аккаунты агентов на порталах — план реализации

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** перевести публикацию на MyHome и ss.ge с общего аккаунта из `.env` на личные аккаунты агентов: хранение учёток, проверка входа, страница «Мои порталы», учётки в карточке сотрудника.

**Architecture:** таблица `portal_accounts` (пароль — каст `encrypted`), `MyHomeAuth`/`SsGeAuth` получают `PortalAccount` и держат токен по ключу аккаунта, фабрика `PortalClients::for()` собирает клиента под аккаунт. Сервис `PortalAccounts` сохраняет, проверяет (джоба в очереди) и стирает учётки; `Publications::start` берёт учётку того, кто нажал.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, PostgreSQL 17, Redis + Horizon, PHPUnit 12, Larastan 5.

**Spec:** `docs/superpowers/specs/2026-11-30-portal-agent-accounts-design.md` (утверждён 30.11). Основа — `docs/superpowers/specs/2026-11-26-portal-publishing-design.md`.

## Global Constraints

- Ветка `feat/portal-publishing`; команды — только в Docker: `docker compose exec -T app composer analyse`, `docker compose run --rm -T test php artisan test --filter=…`, Pint на изменённых файлах; перед сдачей — `bin/ship.sh`.
- Права — только через `App\Access\OrgAccess`.
- Тексты — `lang/{ru,en,ka}/gshome.php`, три языка сразу.
- `SoftDeletes`, важные действия — `App\Crm\Journal::record`; пароль не попадает в журнал, логи, Bugsnag, исключения, HTML.
- Реальные порталы в тестах не вызываются: `Http::fake()`.
- Статусы учётки ровно: `unchecked`, `checking`, `ok`, `auth_failed`, `unavailable`, `phone_not_approved`.
- Ключ кеша токена: `portals:{portal}:token:{account_id}:{credentials_version}`.
- Номер агента — `phones.kind = personal`, первый по `id`, сравнение в 9 цифрах (`PhoneScrubber::nineDigits`).
- Блокируют публикацию только `auth_failed` и `phone_not_approved`.

## Review Focus

1. Пустое поле пароля при сохранении существующей учётки оставляет прежний пароль; пароль никогда не выводится обратно в HTML страницы. → Task 5.
2. Пароль не расшифровывается (сменили `APP_KEY`) → статус `auth_failed` с текстом «введите пароль заново», а не 500. → Task 2, Task 3.
3. Два агента с учётками на одном портале: токен первого не используется для второго. → Task 2.
4. Смена пароля при живом токене в кеше → следующий вход идёт новым паролем. → Task 2.
5. У агента нет личного номера → проверка ss.ge ставит `phone_not_approved` с текстом «добавьте номер в GS Home». → Task 3.

---

### Task 1: Таблица и модель учёток

**Files:**
- Create: `database/migrations/2026_11_30_000000_create_portal_accounts_table.php`, `app/Models/PortalAccount.php`, `app/Portals/PortalAccountStatus.php`, `database/factories/PortalAccountFactory.php`, `tests/Feature/Portals/PortalAccountModelTest.php`
- Modify: `app/Models/User.php` (связь), `app/Models/PortalPublication.php` (`portal_account_id` в `Fillable`, связь `account()`), `app/Access/OrgAccess.php`, `tests/Feature/Access/OrgAccessScopeTest.php`

**Interfaces:**
- Produces: `PortalAccount` (поля из спецификации, `portal` → `Portal`, `status` → `PortalAccountStatus`, `password` — каст `encrypted`, `$hidden = ['password']`), `User::portalAccounts(): HasMany`, `PortalAccountStatus::blocksPublishing(): bool` (true для `AuthFailed`, `PhoneNotApproved`), `OrgAccess::canClearPortalAccountOf(User $by, User $owner): bool`, `OrgAccess::canSeePortalAccountsOf(User $by, User $owner): bool`, фабрика `PortalAccount::factory()->for($user)->portal(Portal::MyHome)`.

- [ ] **Step 1: Тесты** `PortalAccountModelTest`: пароль в базе лежит не открытым текстом (`DB::table` ≠ исходный), модель возвращает исходный; `toArray()`/`toJson()` не содержат `password`; второй живой аккаунт того же человека на том же портале — `UniqueConstraintViolationException`, после `delete()` — можно; CHECK на `portal` и `status` отвергает чужие значения; `portal_publications.portal_account_id` принимает id учётки.
- [ ] **Step 2: Тесты OrgAccess** `test_portal_accounts_rights`: `canClearPortalAccountOf` — true для `Role::Owner` и для самого агента, false для `CompanyOwner`, тимлида, другого агента; `canSeePortalAccountsOf` — true для `Owner`, для `CompanyOwner` своей компании и самого агента, false для `CompanyOwner` чужой компании и тимлида.
- [ ] **Step 3: RED** — `--filter='PortalAccountModelTest|OrgAccessScopeTest'`, падают.
- [ ] **Step 4: Реализация.** Миграция: колонки из спецификации, `credentials_version int default 1`, `status default 'unchecked'`, частичный уникальный индекс `portal_accounts_live ON (user_id, portal) WHERE deleted_at IS NULL`, CHECK в стиле миграции `portal_publications`; `portal_publications.portal_account_id` — nullable FK. Методы OrgAccess — через `canSee`/роль, как соседние.
- [ ] **Step 5: GREEN**, `composer analyse`, Pint, `php artisan migrate` на dev-базе и откат `migrate:rollback --step=1` + снова `migrate`.
- [ ] **Step 6: Commit** `feat(portals): portal_accounts table, model and access rules`.

### Task 2: Вход от аккаунта и фабрика клиентов

**Files:**
- Create: `app/Portals/PortalClients.php`, `tests/Feature/Portals/PortalClientsTest.php`
- Modify: `app/Portals/MyHome/MyHomeAuth.php`, `app/Portals/SsGe/SsGeAuth.php`, `app/Portals/PortalClient.php`, `app/Portals/MyHome/MyHomeClient.php`, `app/Portals/SsGe/SsGeClient.php`, `config/services.php`, `.env.example`, `docs/GSHome/03_Среда_разработки.md`, тесты `MyHomeClientTest`, `SsGeClientTest`, `tests/Unit/Portals/ConfigTest.php`

**Interfaces:**
- Consumes: `PortalAccount` (Task 1).
- Produces: `PortalClients::for(Portal $portal, PortalAccount $account): PortalClient` (бросает `InvalidArgumentException`, если `$account->portal !== $portal` или учётка удалена); `PortalClient::verify(): void` (вход + лёгкий запрос; бросает `PortalAuthFailed` / `PortalUnavailable`), `health(): bool` вызывает `verify()`; `SsGeClient::approvedPhones(): ?array` — `list<string>` в 9 цифрах или `null`, если ответ не разобран; `MyHomeAuth::__construct(PortalAccount $account)`, `SsGeAuth::__construct(PortalAccount $account)`.

- [ ] **Step 1: Тесты** `PortalClientsTest`: `for()` даёт `MyHomeClient`/`SsGeClient`; несовпадение портала и удалённая учётка — `InvalidArgumentException`; два аккаунта на MyHome — вход идёт с логином каждого (тело `POST …/user/auth`), токен первого не попадает в запросы второго (Review Focus 3); смена пароля (`credentials_version` + 1) при токене в кеше — следующий запрос снова логинится новым паролем (Review Focus 4); пароль, который не расшифровывается (записать в `password` строку, зашифрованную другим ключом через `DB::table`), — `PortalAuthFailed` с текстом без секрета (Review Focus 2). `approvedPhones()` на фикстуре `tests/Fixtures/portals/ssge/approved-phones.json` (форма — по `15_API_ss.ge.md:298-312`; недостающее — строка в `_ASSUMED.md`) → `['555123456']`; непонятный ответ → `null`.
- [ ] **Step 2: Перевод существующих тестов** клиентов на учётку из фабрики вместо `config(['services.myhome.username' …])`; ожидаемые ключи кеша — по формату из Global Constraints.
- [ ] **Step 3: RED.**
- [ ] **Step 4: Реализация.** Auth читают логин/пароль из аккаунта; ключ кеша и замка — из Global Constraints; `DecryptException` → `PortalAuthFailed`. `config/services.php`: у `myhome`/`ssge` остаются `enabled`, `timeout`. `.env.example` и `03_Среда` — без `*_USERNAME/*_PASSWORD`; в `03_Среда` абзац: пароли агентов зашифрованы `APP_KEY`, смена ключа — агенты вводят пароли заново.
- [ ] **Step 5: GREEN** `--filter='Portals'`, analyse, Pint.
- [ ] **Step 6: Commit** `refactor(portals): login per agent account, PortalClients factory`.

### Task 3: Сервис учёток и проверка входа в очереди

**Files:**
- Create: `app/Portals/PortalAccounts.php`, `app/Jobs/CheckPortalAccount.php`, `tests/Feature/Portals/PortalAccountsTest.php`
- Modify: `config/horizon.php` (supervisor `portals`, `maxProcesses = 1`, во всех окружениях), `app/Crm/Journal.php` (`PORTAL_ACCOUNT_SAVED = 'portal_account.saved'`, `PORTAL_ACCOUNT_CLEARED = 'portal_account.cleared'`), `lang/{ru,en,ka}/gshome.php` (тексты статусов)

**Interfaces:**
- Consumes: Task 1, `PortalClients::for`, `PortalClient::verify()`, `SsGeClient::approvedPhones()` (Task 2).
- Produces: `PortalAccounts::save(User $agent, Portal $portal, string $login, ?string $password, User $by): PortalAccount`; `PortalAccounts::check(PortalAccount $account): PortalAccount`; `PortalAccounts::clear(PortalAccount $account, User $by): void`; `PortalAccounts::current(User $user, Portal $portal): ?PortalAccount`; `PortalAccounts::agentPhone(User $user): ?string` (9 цифр); `CheckPortalAccount` (`ShouldQueue`, `$tries = 1`, аргумент — id учётки, `onQueue('portals')`).

- [ ] **Step 1: Тесты** `PortalAccountsTest`:
  - `save` чужой учётки (`$by !== $agent`) → `CrmForbidden`; новая учётка → `checking`, джоба поставлена (`Queue::fake`), журнал без пароля в свойствах;
  - повторное `save` с пустым паролем — пароль прежний, `credentials_version` не растёт, если логин тот же; новый пароль или логин → +1;
  - `check`: вход ок → `ok`, `checked_at`; `PortalAuthFailed` → `auth_failed`; `PortalUnavailable` → `unavailable`; пароль не расшифровывается → `auth_failed` (Review Focus 2);
  - ss.ge: номер агента среди подтверждённых → `ok`, `phone_approved = true`; нет среди них → `phone_not_approved`, `false`; `approvedPhones()` = `null` → `ok`, `phone_approved = null`; у агента нет личного номера → `phone_not_approved` (Review Focus 5);
  - MyHome: `phone_approved` остаётся `null`;
  - `clear` владельцем группы и самим агентом — мягкое удаление + журнал; тимлидом — `CrmForbidden`.
- [ ] **Step 2: RED.**
- [ ] **Step 3: Реализация** по спецификации, раздел «Проверка при сохранении»; права — `OrgAccess` из Task 1.
- [ ] **Step 4: GREEN**, analyse, Pint; `docker compose restart horizon` и убедиться, что supervisor `portals` поднят (`php artisan horizon:supervisors`).
- [ ] **Step 5: Commit** `feat(portals): PortalAccounts service and queued login check`.

### Task 4: Публикация с учётки того, кто нажал; типы по таблице

**Files:**
- Modify: `app/Portals/Publications.php`, `app/Portals/DraftBuilder.php`, `app/Portals/MyHome/MyHomeMapper.php`, `app/Portals/SsGe/SsGeMapper.php`, `docs/GSHome/02_Решения.md`, `docs/GSHome/00_Навигатор.md`, `docs/superpowers/plans/2026-11-26-portal-publishing.md` (задача 6: «`PortalAuthFailed` в джобе → учётка `auth_failed`»), тесты `PublicationsTest`, `DraftBuilderTest`, `MyHomeClientTest`, `SsGeClientTest`, `DraftToPortalsTest`

**Interfaces:**
- Consumes: `PortalAccounts::current()`, `PortalAccountStatus::blocksPublishing()`, `PortalAccounts::agentPhone()`.
- Produces: `Publications::start(ListingPin $pin, User $user, array $portals, ListingDraft $draft): array` — сигнатура прежняя; каждая строка получает `portal_account_id`.

- [ ] **Step 1: Тесты**
  - `start` без учётки портала → `PortalRejected` с текстом «подключите … на странице „Мои порталы“», строк нет; `auth_failed` / `phone_not_approved` → `PortalRejected` со своими текстами; `unchecked`, `checking`, `unavailable`, `ok` — строка создаётся с `portal_account_id` учётки `$user` (не держателя пина, когда тимлид действует за агента);
  - мапперы: тип `house` при пустой таблице → `PortalRejected('тип не поддерживается порталом')` до HTTP; добавленный в тесте `config(['portals.myhome.property_types.house' => 99])` → отправляется с `real_estate_type_id = 99` (правило «есть id», а не «квартира»);
  - `DraftBuilder::build` берёт номер `PortalAccounts::agentPhone($user)` (личный, первый по id); параметр `$phoneE164` удалить вместе с его тестами.
- [ ] **Step 2: RED.**
- [ ] **Step 3: Реализация.** Тексты — в `lang`. В `02_Решения.md` запись 2026-11-29 «На порталы пока публикуем только квартиры» переписать: «отправляем тип, для которого в `config/portals` есть id портала (решение владельца 2026-11-30, п. 3); сейчас это только квартиры». В навигаторе строку «Кода ещё нет» заменить на «задачи 1–5 и аккаунты агентов — в коде». Новая запись 2026-11-30 «Учётки агентов» (Решение / Почему / Чем платим: смена `APP_KEY`, стёртая учётка — объявления не управляются из GS Home).
- [ ] **Step 4: GREEN** `--filter='Portals|Publications'`, analyse, Pint, Prettier на md.
- [ ] **Step 5: Commit** `feat(portals): publish from the clicker's own account; types by portal id`.

### Task 5: Экраны: «Мои порталы» и учётки в карточке сотрудника

**Files:**
- Create: `app/Filament/Pages/MyPortals.php`, `resources/views/filament/pages/my-portals.blade.php`, `tests/Feature/Filament/MyPortalsTest.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (пункт меню пользователя), `app/Filament/Resources/Users/Pages/ViewUser.php` (секция «Порталы» + действие «Стереть учётку»), `lang/{ru,en,ka}/gshome.php`, `tests/Feature/Filament/…` для `ViewUser`

**Interfaces:**
- Consumes: `PortalAccounts::save/clear/current`, `OrgAccess::canSeePortalAccountsOf/canClearPortalAccountOf`, `CheckPortalAccount`.

- [ ] **Step 1: Тесты (Livewire)**
  - агент сохраняет логин и пароль MyHome → учётка `checking`, джоба в очереди, уведомление «сохранено, проверяем вход»;
  - страница после сохранения не содержит пароль (`assertDontSee('s3cret-pass')`) (Review Focus 1); повторное сохранение с пустым паролем оставляет прежний (Review Focus 1);
  - статусы показываются текстами из `lang` (`ok`, `auth_failed`, `phone_not_approved` с номером агента); кнопка «Проверить снова» ставит джобу;
  - в `ViewUser` владелец группы видит логин и статус, стирает учётку (подтверждение); владелец компании видит, но действия нет; тимлид не видит секцию; пароль нигде не выводится;
  - языки `ru`, `en`, `ka` — подписи на месте.
- [ ] **Step 2: RED.**
- [ ] **Step 3: Реализация.** Разметка — по эскизу в спецификации, раздел «Экраны»; статус обновляется `wire:poll.5s`, пока есть учётка в `checking`. Пароль — поле `password`, `dehydrated` только если заполнено, значение в форму не подставляется.
- [ ] **Step 4: GREEN**, analyse, Pint, Prettier на blade; инспекции PhpStorm по изменённым файлам.
- [ ] **Step 5: Визуально.** visual-audit страниц `/admin/my-portals` и карточки сотрудника на 375–1920 (как в проверке PR 22: `storageState` для `gshome-agent` / владельца).
- [ ] **Step 6: Commit** `feat(portals): My portals page and portal accounts on the staff card`.

### Завершение

- [ ] `bin/ship.sh` — «ЧИСТО».
- [ ] Итоговое ревью ветки.
