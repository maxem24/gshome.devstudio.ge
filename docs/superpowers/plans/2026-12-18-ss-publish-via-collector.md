# Публикация на ss.ge через сборщика агента — план реализации

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** GS Home перестаёт ходить на ss.ge с сервера (Cloudflare 403 с 13.12) и выполняет каждый запрос к ss.ge через API порталов Real Estate руками сборщика агента (JS Home Pro на его маке).

**Architecture:** Логика ss.ge (`SsGeClient`, `SsGeMapper`, слот черновика, phoneId, статус 6, `payment`, `createSentKey`) остаётся как есть; меняется только транспорт. Новый `SsGeGateway` — интерфейс «запрос к ss.ge», его реализация `CollectorSsGeGateway` ставит `POST /api/v1/portal-requests` и ждёт итог (long-poll 50 с + `GET ?wait=50` до `deadline_at`). Джоба `PortalAction` остаётся синхронной, но с долгим таймаутом и несколькими процессами supervisor'а; каждая операция — отдельный `portal-request` со своим `request_key`. Связка агента со сборщиком и копия учёток ss.ge — новый сервис `CollectorBindings` и блок в «Моих порталах». MyHome не трогаем: он работает с сервера.

**Tech Stack:** Laravel 13, Filament 5 (Livewire), Horizon/Redis, PHPUnit 12 (`Http::fake`), Larastan 5.

**Spec:**
- `~/Sites/real-estate.devstudio.ge/docs/RealEstate/16_API_порталы.md` (ветка `master`) — контракт API, коды, сроки;
- `TASK-ss-publish-via-collector.md` в корне (задание; после выполнения удалить, не коммитить);
- `docs/GSHome/02_Решения.md` — «2026-12-17 — ss.ge публикует сборщик агента; в GS Home — одно нажатие, без черновика».

## Global Constraints

- Ключ — тот же `REAL_ESTATE_API_KEY` (клиент «js home», флаг «Доступ к порталам» включён 18.12). Новых переменных `.env` нет.
- Ответы `collector-bindings/*` и `portal-requests` — **без обёртки `data`**; ошибки `{"error": {"code", "message"}}`.
- `agent_ref` = `(string) $user->id` владельца учётки (`portal_accounts.user_id`), не того, кто нажал. `agent_name` = `$user->name` (≤120).
- `expect_login` = `portal_accounts.login` строки публикации.
- `request_key` ≤120, уникален навсегда для одной попытки: `{префикс}-{n}`, префикс публикации `pub-{publicationId}-{runId}`, проверки учётки `acc-{accountId}-{uuid}`; `n` — счётчик запросов внутри клиента с 1.
- **Статус решает, а не код:** `done` — разбирать `result`; `failed` и `expired` — на портал не уходило; `unknown` — не повторять вслепую.
- Никаких автоповторов, кроме одного: `result.http_status = 401` → `op: session` → **один** повтор с новым ключом.
- `credentials.version` = `$account->id * 1_000_000 + $account->credentials_version` (монотонно и после `clear`: новая учётка получает больший `id`).
- PUT учёток идемпотентен (ответ Real Estate 18.12): без изменения логина/пароля `config_version` не растёт, профиль не стирается. Поэтому досылаем смело: после ввода кода (первый `bound = true` или смена `collector.name`) и на `login_mismatch`. Порядок — привязка → PUT → `session`.
- `login_mismatch` (в том числе `session` без учётки) → PUT учётки этого аккаунта → **один** повтор с новым ключом; второй `login_mismatch` → ошибка агенту.
- Запросы одного агента — строго по одному: всё, что ходит на ss.ge, идёт под `WithoutOverlapping('portal-account:'.$accountId)`.
- Портал в `portal-requests` — только `ssge`; публикация MyHome остаётся на `MyHomeClient` с сервера. Учётки сборщику уходят **обе** — ss.ge и MyHome (решение пользователя 18.12: логин myhome агента — и для сбора).
- Тексты агенту — ключами `gshome.portals.*` в `lang/{ru,en,ka}/gshome.php` (все три языка).
- Пароль не попадает в журнал, исключения, Bugsnag и сериализованные джобы (джобы берут id).

## Review Focus

1. Сборщик выключен или старый, а агент жмёт «Опубликовать»: через ≤2 мин строка — понятная ошибка «программа не запущена / обновите», а не «выполняется» навсегда и не `auth_failed`. → тест в Task 2 (`expired`/`collector_offline`, 409 `collector_too_old`).
2. `unknown` на `create-application`: строка становится `unknown` с id черновика, повторной публикации нет; `unknown` на любом другом запросе — «связь со сборщиком потеряна», а не «исход неизвестен». → тест в Task 2 и Task 3.
3. Агент привязал новый мак и сразу жмёт «Опубликовать», а страницу «Мои порталы» после ввода кода не дождался: первый запрос получает `login_mismatch` → учётка досылается → повтор проходит. → тест в Task 3.
4. Агент стёр учётку ss.ge или его заблокировали: на сайт уходит `clear` / `DELETE` связки. → тесты в Task 5 и Task 7.
5. Две джобы одного агента (проверка учётки и публикация) одновременно: идут по очереди, а не истекают `collector_offline`. → тест в Task 6.

---

### Task 1: Клиент API порталов Real Estate

**Files:**
- Create: `app/RealEstate/Collector/CollectorApi.php`
- Create: `app/RealEstate/Collector/BindingStatus.php`
- Create: `app/RealEstate/Collector/PortalRequestResult.php`
- Create: `app/RealEstate/Collector/CollectorApiException.php`
- Test: `tests/Feature/RealEstate/CollectorApiTest.php`

**Interfaces:**
- Produces:
  - `CollectorApi::issueCode(User $agent): array{code: string, expires_at: CarbonImmutable}` — `POST collector-bindings/codes`.
  - `CollectorApi::binding(User $agent): BindingStatus` — `GET collector-bindings/{agent_ref}`.
  - `CollectorApi::unbind(User $agent): void` — `DELETE collector-bindings/{agent_ref}` (204 всегда).
  - `CollectorApi::putCredentials(int $userId, string $portal, string $login, string $password, int $version): void`; `clearCredentials(int $userId, string $portal): void`.
  - `CollectorApi::submit(array $request): PortalRequestResult` — `POST portal-requests`, затем `GET portal-requests/{id}?wait=50`, пока статус не финальный и `now() < deadline_at + 15 с`.
  - `final readonly class BindingStatus { bool $bound; ?string $name; bool $online; ?string $version; bool $portalsReady }`.
  - `final readonly class PortalRequestResult { string $id; string $status; ?string $errorCode; ?array $result; }` + `isFinal(): bool`.
  - `CollectorApiException extends RuntimeException { string $errorCode; int $httpStatus; }` — для ошибок постановки: `portal_access_denied` 403, `not_bound`/`collector_too_old`/`request_key_reused` 409, `portal_unsupported` 422, `too_many_codes` 429, `invalid_credentials` 422, сеть — `errorCode = 'unavailable'`.

- [ ] **Step 1: Тесты** (`Http::fake` на `config('services.real_estate.url')`):
  - `test_issue_code_posts_agent_ref_and_name_and_returns_code` — тело `{"agent_ref":"42","agent_name":"Ana"}`, ответ 201 → `code === 'K7M2QX9P'`.
  - `test_binding_unbound_and_bound` — `{"bound":false}` → `bound false`; полный ответ → `portalsReady true`, `name 'MacBook Ани'`.
  - `test_submit_returns_done_from_long_poll` — POST → 200 `done` → один запрос.
  - `test_submit_polls_get_with_wait_after_202` — POST 202 `queued`, GET `?wait=50` → `leased` 202, затем `done`; в истории два GET.
  - `test_submit_stops_after_deadline_and_returns_last_status` — `Carbon::setTestNow`, `deadline_at` в прошлом → возвращает последний ответ, не опрашивает бесконечно.
  - `test_submit_409_collector_too_old_throws_with_code` — `CollectorApiException::errorCode === 'collector_too_old'`.
  - `test_password_never_in_exception_message` — PUT с паролем `s3cr3t` отвечает 422 → в `getMessage()` нет `s3cr3t`.
- [ ] **Step 2:** `docker compose run --rm test php artisan test --filter CollectorApiTest` — FAIL (класса нет).
- [ ] **Step 3: Реализация.** Своя `PendingRequest`: `baseUrl(config('services.real_estate.url'))`, `withToken(key)`, `acceptJson()`, `connectTimeout(5)`, `timeout(60)` (long-poll 50 с), **без** `retry()`. Тело ответа читается как есть (без `data`). Клиент не пишет тела запросов в лог.
- [ ] **Step 4:** тот же фильтр — PASS; `docker compose exec app composer analyse` — 0 ошибок.
- [ ] **Step 5:** коммит `feat(portals): Real Estate collector API client`.

### Task 2: Шлюз ss.ge через сборщика

**Files:**
- Create: `app/Portals/SsGe/SsGeGateway.php` (interface)
- Create: `app/Portals/SsGe/SsGeResponse.php`
- Create: `app/Portals/SsGe/CollectorSsGeGateway.php`
- Test: `tests/Feature/Portals/CollectorSsGeGatewayTest.php`

**Interfaces:**
- Consumes: `CollectorApi::submit`, `PortalRequestResult` (Task 1).
- Produces:
  - `interface SsGeGateway { session(): array{login: string, profile_id: ?string}; http(string $method, string $path, array $query = [], ?array $json = null, bool $create = false, ?int $draftId = null): SsGeResponse; upload(string $photoUrl, int $applicationId): SsGeResponse; }`
  - `final readonly class SsGeResponse { int $status; mixed $json; string $body; bool $challenge; }` + `json(?string $key = null): mixed` (dot-доступ как у Laravel `Response::json`).
  - `CollectorSsGeGateway::__construct(CollectorApi $api, PortalAccount $account, string $keyPrefix)`.
  - `PortalAccount::collectorVersion(): int` = `$this->id * 1_000_000 + $this->credentials_version` (в `app/Models/PortalAccount.php`, этим же таском).

Соответствие итогов исключениям (одно место — `CollectorSsGeGateway::outcome()`):

| итог | исключение | ключ текста |
|---|---|---|
| `done` | — (вернуть `SsGeResponse`) | |
| `done`, `http_status` 401 | `session()` → один повтор с новым ключом; второй 401 → `PortalAuthFailed` | |
| `failed` `auth_failed` | `PortalAuthFailed` | `gshome.portals.errors.auth_failed` |
| `failed`/`expired` `collector_offline`; 409 `collector_too_old`; 409/`expired` `not_bound` | `PortalUnavailable` | `…errors.collector_offline` / `collector_too_old` / `collector_not_bound` |
| `failed` `needs_human` / `challenge` / `unavailable` | `PortalUnavailable` | `…errors.ssge_needs_human` / `ssge_challenge` / `unavailable` |
| `failed` `login_mismatch` | `putCredentials` этой учётки → один повтор с новым ключом; снова → `PortalUnavailable` | `…errors.collector_login_mismatch` |
| `failed` `photo_*` | `PortalRejected` | `…errors.photo_{код без префикса}` |
| `failed` `not_allowed`, 403 `portal_access_denied`, 409 `request_key_reused`, 422 | `PortalException` (ошибка кода → Bugsnag) | |
| `unknown` и `$create = true` | `PortalOutcomeUnknown(…, (string) $draftId)` | `…errors.collector_lost_create` |
| `unknown`, остальные | `PortalUnavailable` | `…errors.collector_lost` |

- [ ] **Step 1: Тесты** (через `Http::fake` Real Estate):
  - `test_http_sends_method_path_query_json_and_expect_login` — тело POST содержит `portal: ssge`, `op: http`, `expect_login` = логин учётки, `agent_ref` = `user_id`.
  - `test_request_keys_are_prefix_and_sequence` — два вызова → `p-1`, `p-2`.
  - `test_401_runs_session_and_retries_once_with_new_key` — ответы: `done{401}`, `done{session}`, `done{200}` → ключи `p-1`, `p-2`, `p-3`, результат 200.
  - `test_unknown_on_create_is_outcome_unknown_with_draft_id` — `PortalOutcomeUnknown`, `externalId() === '555'`.
  - `test_unknown_on_other_request_is_unavailable` — не `PortalOutcomeUnknown`.
  - `test_expired_collector_offline_is_unavailable_with_key` — `PortalException::key() === 'gshome.portals.errors.collector_offline'`.
  - `test_upload_sends_upload_from_url_with_application_id` — `op: upload_from_url`, `path: RealEstate/upload-image`, `field: content`, `extra_fields: {applicationId: 77}`.
  - `test_challenge_flag_is_passed_through` — `done{403, challenge: true}` → `SsGeResponse::$challenge`.
  - `test_login_mismatch_pushes_credentials_and_retries_once` — `failed{login_mismatch}` → PUT `credentials` с `version = PortalAccount::collectorVersion()` → повтор `p-2` → `done`; второй `login_mismatch` → `PortalUnavailable` с ключом `collector_login_mismatch`, третьего запроса нет.
- [ ] **Step 2:** `--filter CollectorSsGeGatewayTest` — FAIL.
- [ ] **Step 3:** реализация по таблице. Методы и пути не проверяет (это делает сборщик), счётчик `n` — свойство экземпляра. Имена ключей текста и способ их передачи — как у существующих `PortalException::because()` / `withKey()`.
- [ ] **Step 4:** фильтр — PASS; `composer analyse`.
- [ ] **Step 5:** коммит `feat(portals): ss.ge gateway through the agent's collector`.

### Task 3: `SsGeClient` на шлюзе; вход с сервера убрать

**Files:**
- Modify: `app/Portals/SsGe/SsGeClient.php` (конструктор, `request()`/`send()`/`checked()` → `SsGeResponse`, `uploadPhoto()`, `profileUserId()`, `isNotFound()`, `stillDraft()`)
- Modify: `app/Portals/PortalClients.php` — `for(Portal $portal, PortalAccount $account, ?string $keyPrefix = null)`
- Delete: `app/Portals/SsGe/SsGeAuth.php`, фикстуры входа `tests/Fixtures/portals/ssge/{csrf,signin,login-ajax,session}.json`, `login-page.html`
- Modify: `tests/Feature/Portals/SsGeClientTest.php` (переписать на шлюз), `tests/Feature/Portals/PortalClientsTest.php`
- Create: `tests/Support/FakeSsGeGateway.php`

**Interfaces:**
- Consumes: `SsGeGateway`, `SsGeResponse` (Task 2).
- Produces: `new SsGeClient(SsGeGateway $gateway, SsGeMapper $mapper)`; `PortalClients::for(..., $keyPrefix)` — для ss.ge собирает `CollectorSsGeGateway` с префиксом `$keyPrefix ?? 'gsh-'.Str::uuid()`.
- `FakeSsGeGateway implements SsGeGateway` — очередь заготовленных `SsGeResponse` по `"METHOD path"`, журнал вызовов `calls(): list<array{method, path, query, json}>`, `uploads(): list<array{url, applicationId}>`.

Поведение, которое меняется:
- `profileUserId()` берёт `profile_id` из `session()` (первый вызов за жизнь клиента; без `profile_id` — `GET Account/profile`, как сейчас).
- `approvedPhoneIds()` мемоизируется на экземпляр: в публикации он вызывался дважды.
- `uploadPhoto()` больше не скачивает фото (`PhotoFetcher` у ss.ge не нужен) — `gateway->upload($url, $applicationId)`, разбор ответа — прежний `imageFrom()`.
- `create-application` идёт с `create: true, draftId: $id`; `markCreateSent` (`$beforeCreate`) вызывается прямо перед ним, как сейчас.
- `checked()`: `403` и `$response->challenge` → `PortalUnavailable` с ключом `…errors.ssge_challenge`; остальное как было.

- [ ] **Step 1: Перенести тесты** `SsGeClientTest` на `FakeSsGeGateway`: удалить тесты входа (`test_login_*`, `test_token_*`); остальные сохранить с теми же утверждениями. Добавить:
  - `test_publish_runs_session_profile_phones_draft_uploads_and_create_in_order` — порядок путей: `GET RealEstate/get-draft`, `GET Account/user-approved-phone-number-list-with-phone-check`, `POST RealEstate/create-draft`, upload ×2, `GET RealEstate/get-draft`, `POST PaidService/create-application`, `GET RealEstate/get-edit-application`; `GET Account/profile` не вызывается, если `session()` дал `profile_id`.
  - `test_phone_list_is_read_once_per_client`.
  - `test_uploads_go_by_url_without_downloading` — `Http::assertNothingSent()` для хостов фото.
  - `test_challenge_response_is_unavailable_not_auth_failed`.
  - `test_paid_from_balance_is_published` — фикстура `create-application-paid.json` (`payment.success true`, `data.notEnoghBalance false`) → `PublishedRef` с `detailsUrl`.
- [ ] **Step 2:** `--filter SsGeClientTest` — FAIL.
- [ ] **Step 3:** реализация.
- [ ] **Step 4:** `--filter 'SsGeClientTest|PortalClientsTest|PublicationActionsTest|DraftToPortalsTest'` — PASS; `composer analyse`; `grep -rn SsGeAuth app tests` пусто.
- [ ] **Step 5:** коммит `refactor(portals): ss.ge client talks through the collector gateway`.

### Task 4: Проверка учётки ss.ge через сборщика

**Files:**
- Modify: `app/Portals/PortalAccountStatus.php` — новые `NotBound = 'not_bound'`, `CollectorOffline = 'collector_offline'`, `NeedsHuman = 'needs_human'`
- Modify: `app/Portals/PortalAccounts.php::check()`
- Modify: `app/Jobs/CheckPortalAccount.php` — `middleware()` с тем же `WithoutOverlapping('portal-account:'.$accountId)` (`releaseAfter(10)`, `expireAfter(PortalAction::LOCK_SECONDS)`), `timeout = 600`, `retryUntil()` +15 мин вместо `tries = 1`, `maxExceptions = 1`
- Modify: `lang/{ru,en,ka}/gshome.php` — `portals.account_status.{not_bound,collector_offline,needs_human}`
- Test: `tests/Feature/Portals/PortalAccountsTest.php`

**Interfaces:**
- Consumes: `PortalClients::for(..., 'acc-'.$account->id.'-'.Str::uuid())` (Task 3).
- Produces: статусы для Task 6 и 7; `blocksPublishing()` не меняется (новые статусы публикацию не запрещают: сборщик может включиться к моменту нажатия).

- [ ] **Step 1: Тесты:**
  - `test_ssge_check_not_bound_sets_not_bound` (409 `not_bound`).
  - `test_ssge_check_collector_offline_sets_collector_offline` (`expired`/`collector_offline` и 409 `collector_too_old`).
  - `test_ssge_check_needs_human_sets_needs_human`.
  - `test_ssge_check_ok_and_phone_approved_via_collector` — `session` + список номеров → `ok`, `phone_approved true`.
  - `test_myhome_check_unchanged` — MyHome по-прежнему с сервера.
- [ ] **Step 2:** FAIL. **Step 3:** в `check()` ловить `PortalUnavailable` с ключами `collector_not_bound` / `collector_offline` / `collector_too_old` / `ssge_needs_human` и ставить соответствующий статус; остальное — как было. **Step 4:** PASS + `composer analyse`.
- [ ] **Step 5:** коммит `feat(portals): ss.ge account check runs on the agent's collector`.

### Task 5: Связка и копия учёток — `CollectorBindings`

**Files:**
- Create: `app/Portals/CollectorBindings.php`
- Create: `app/Jobs/SyncCollectorCredentials.php` (аргументы: `userId`, `portal`, `?accountId`; `accountId = null` — `clear`; очередь `portals`)
- Modify: `app/Portals/PortalAccounts.php` — `save()` ставит `SyncCollectorCredentials` с id учётки (оба портала); `clear()` — с `null`
- Test: `tests/Feature/Portals/CollectorBindingsTest.php`

**Interfaces:**
- Consumes: `CollectorApi` (Task 1), `PortalAccount::collectorVersion()` (Task 2).
- Produces:
  - `CollectorBindings::issueCode(User $agent): array{code: string, expires_at: CarbonImmutable}` — `CrmForbidden`, если `! $agent->role->hasTeam()`.
  - `CollectorBindings::status(User $agent): BindingStatus` — кеш 20 с, ключ `collector-binding:{id}`; `forget(User $agent): void`.
  - `CollectorBindings::reconcile(User $agent): BindingStatus` — свежий статус (мимо кеша); если `bound` и (прошлый кешированный статус был `!bound` или другой `name`) → `pushAll($agent)`; кладёт статус в кеш.
  - `CollectorBindings::pushAll(User $agent): void` — PUT всех живых учёток агента (ss.ge и MyHome); `409 not_bound` — тихо.
  - `CollectorBindings::unbind(User $agent): void` — `DELETE`, `forget`.
- Без миграций: PUT идемпотентен на стороне Real Estate, хранить «что уже отправлено» не нужно.

- [ ] **Step 1: Тесты:**
  - `test_reconcile_pushes_after_bound_turns_true_and_on_new_collector_name` — `{"bound": false}` → `bound` с `name A` → PUT; снова `A` → без PUT; `name B` → PUT.
  - `test_save_account_queues_sync_with_new_version` (ss.ge и MyHome) — смена пароля → PUT с `version = id*1_000_000 + 2`.
  - `test_clear_account_sends_clear` (поле `portal` — `ssge`/`myhome`).
  - `test_not_bound_push_is_quiet`.
  - `test_myhome_account_is_pushed_with_portal_myhome`.
  - `test_version_grows_after_clear_and_new_account`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация; пароль читается из модели в `handle()`, в джобе только id. **Step 4:** PASS + `composer analyse`.
- [ ] **Step 5:** коммит `feat(portals): bind agent to collector and sync ss.ge credentials`.

### Task 6: Джоба публикации под долгие запросы; ss.ge — одно нажатие

**Files:**
- Modify: `app/Jobs/PortalAction.php` — `timeout = 1200`, `LOCK_SECONDS = 1220`, `WAIT_MINUTES = 30`; `PortalClients::for($row->portal, $account, 'pub-'.$row->id.'-'.$this->runId)`
- Modify: `config/horizon.php` — `supervisor-portals`: `timeout 1260`, `maxProcesses 4` (оба окружения, если переопределены ниже в файле)
- Modify: `config/queue.php` — `redis-portals.retry_after` = 1320
- Modify: `app/Portals/Publications.php::saveDraft()` — для `Portal::SsGe` отказ `PortalRejected::because('gshome.portals.action.ssge_no_drafts')`
- Modify: `app/Filament/Pages/Concerns/ManagesPortalPublications.php` — кнопка «Сохранить в черновик» скрыта для ss.ge; подсказка в блоке ss.ge по `CollectorBindings::status()`: не привязан / не в сети / старая версия (кнопка «Опубликовать» остаётся: статус мог устареть)
- Test: `tests/Feature/Portals/PublicationActionsTest.php`, `tests/Feature/Filament/ListingViewPortalsTest.php`, `tests/Feature/Portals/PortalActionTimeoutsTest.php` (новый)

- [ ] **Step 1: Тесты:**
  - `test_timeouts_are_ordered` — `PortalAction::timeout < LOCK_SECONDS < supervisor timeout < retry_after`; `CheckPortalAccount::timeout < supervisor timeout`.
  - `test_check_and_publish_share_account_lock` — оба `middleware()` дают одинаковый ключ `WithoutOverlapping`.
  - `test_ssge_save_draft_is_refused`; `test_myhome_save_draft_still_works`.
  - `test_ssge_card_hides_save_draft_and_shows_collector_hint` (Livewire, `Http::fake` статуса связки `{"bound": false}`).
  - `test_publish_request_keys_carry_publication_and_run`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** `--filter 'PublicationActionsTest|ListingViewPortalsTest|PortalActionTimeoutsTest'` PASS + `composer analyse`.
- [ ] **Step 5:** коммит `feat(portals): ss.ge one-press publish through the collector`.

### Task 7: «Мои порталы» — блок программы; отвязка при блокировке

**Files:**
- Modify: `app/Filament/Pages/MyPortals.php` — `binding()` (через `reconcile`), `issueCode()`, `unbind()`; `wire:poll.5s` только пока показан код и связки ещё нет
- Modify: `resources/views/filament/pages/my-portals.blade.php` — карточка «Программа JS Home Pro»: имя мака, в сети, версия; код крупно + «действует до HH:MM»; «Получить код» / «Отвязать»
- Modify: `app/Org/UserLifecycle.php` — `block()` и `archive()` после коммита ставят `UnbindCollector` (новая джоба `app/Jobs/UnbindCollector.php`, `user_id`)
- Modify: `lang/{ru,en,ka}/gshome.php` — `portals.collector.*`, `portals.errors.{collector_*,ssge_needs_human,ssge_challenge,photo_*}`, `portals.action.ssge_no_drafts`
- Test: `tests/Feature/Filament/MyPortalsTest.php`, `tests/Feature/Org/UserLifecycleCollectorTest.php`

- [ ] **Step 1: Тесты:**
  - `test_issue_code_shows_code_and_expiry`; `test_429_too_many_codes_shows_message`.
  - `test_bound_card_shows_name_and_online`; `test_not_ready_shows_update_hint`.
  - `test_unbind_calls_delete`.
  - `test_page_reconciles_and_pushes_credentials_after_new_binding`.
  - `test_block_and_archive_queue_unbind`.
  - `test_all_new_lang_keys_exist_in_ru_en_ka`.
- [ ] **Step 2:** FAIL. **Step 3:** реализация. **Step 4:** PASS + `composer analyse`.
- [ ] **Step 5:** коммит `feat(portals): collector binding card in My portals; unbind on block`.

### Task 8: Документация, сдача, живая проверка

**Files:**
- Modify: `docs/GSHome/02_Решения.md` — решение 18.12 «как сделано» (транспорт, ключи, таймауты, version, маркер связки); TODO «Запасной путь…» закрыть ссылкой
- Modify: `docs/GSHome/15_API_ss.ge.md` — вверху: «с 18.12 запросы идут через сборщика, см. 16_API_порталы Real Estate»; раздел «Получение токена» пометить историей
- Modify: `docs/GSHome/16_QA_публикация_на_порталы.md` — шаги QA: привязка, учётка, публикация, снятие
- Modify: `docs/GSHome/00_Навигатор.md` при необходимости
- Delete: `TASK-ss-publish-via-collector.md` (не коммитится)

- [ ] **Step 1:** инспекции PhpStorm по каждому изменённому файлу (`mcp__phpstorm__get_file_problems`, errorsOnly) — 0 ошибок.
- [ ] **Step 2:** `bin/ship.sh` — зелёный (полный сьют, PHPStan, Pint).
- [ ] **Step 3:** `bin/ship.sh --pr "ss.ge publishing through the agent's collector"`.
- [ ] **Step 4 (с пользователем, после деплоя):** демо-агент → «Мои порталы» → код → ввод в JS Home Pro на маке John → учётка ss.ge тестового аккаунта → «Проверить» = ok → «Опубликовать» на одном объекте → объявление на ss.ge → «Снять». Деньги: сверх бесплатного лимита публикация списывает ~0,10 ₾ — пользователь подтверждает перед шагом.
- [ ] **Step 5:** удалить файл задания, коммит документации.

## Ответы Real Estate (18.12) и что осталось

1. **Повторный PUT безопасен** — учтено: маркера связки и миграций нет, досылка — по `reconcile` и на `login_mismatch`. `bound_at` в ответе GET не нужен.
2. **`create-application` 18.12:** `application.success = true`, `detailsUrl`, `payment = {success: true, errors: null, data: {notEnoghBalance: false, currentBalance: 0}}`; баланс 0.4 → 0.3. Нехватка денег — `payment.success = false`, `errors: ["Balance not enough"]`, `data.notEnoghBalance = true`, заявка остаётся черновиком. Текущий `publishedFrom()` верен; в Task 3 добавить фикстуру `create-application-paid.json` с этим `payment` и тест «успех с баланса = опубликовано».
3. **Тело `paidServices`** — наше `applicationPayload()` совпадает с проверенным.
4. **`session` без учётки** → `failed` / `login_mismatch` — учтено в Task 2.
5. **Решено 18.12:** о списании с баланса ss.ge агента не предупреждаем — как сейчас (окно только при нехватке денег).
6. **Решено 18.12:** учётки MyHome тоже уходят сборщику (Task 5); публикация MyHome — по-прежнему с сервера.
