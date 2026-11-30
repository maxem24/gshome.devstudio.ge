# Черновик, публикация и синхронизация с порталами — план реализации

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** из карточки объекта агент сохраняет объявление в черновик на MyHome и ss.ge, публикует, подтягивает данные с портала и разбирает расхождения («Отправить наше» / «Принять с портала»).

**Architecture:** наша копия объявления (`ListingDraft`) хранится в `portal_publications.payload`; клиенты порталов получают `saveDraft / deleteDraft / publishDraft / fetch`; `Publications` ставит задание `PortalAction` в очередь `portals` (по одному на аккаунт); `PortalListing` — нормализованное прочитанное с портала, `PortalDiff` — сравнение скалярных полей. Экран — секция «Порталы» в `ListingView`.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, PostgreSQL 17, Redis + Horizon, PHPUnit 12, Larastan 5.

**Spec:** `docs/superpowers/specs/2026-11-30-portal-draft-publish-sync-design.md` (утверждён 30.11, раздел «Уточнения» — обязателен). Основа: `2026-11-26-portal-publishing-design.md`, `2026-11-30-portal-agent-accounts-design.md`.

## Global Constraints

- Ветка `feat/portal-publishing`; команды только в Docker (`docker compose exec -T app composer analyse`, `docker compose run --rm -T test php artisan test --filter=…`, Pint, Prettier); в конце `bin/ship.sh`.
- Права — `OrgAccess` / `Pins::canManage`; тексты — `lang/{ru,en,ka}/gshome.php`; `SoftDeletes`; действия — `Journal::record`.
- Реальные порталы в тестах не вызываются (`Http::fake`); фикстуры — по живым ответам 30.11 (см. «Снятые ответы»), неснятое — в `tests/Fixtures/portals/*/_ASSUMED.md`.
- Секреты не попадают в логи, журнал, `payload`, `response`, `portal_state`, исключения (`App\Portals\Secrets::scrub`).
- Задания: очередь `portals`, подключение `config('queue.portals_connection')`, `tries = 1`, `$timeout = 170`, `WithoutOverlapping('portal-account:'.$portal_account_id)`; ошибки — `PortalOutcomeUnknown` → статус `unknown`; `PortalAuthFailed` → учётка `auth_failed`.
- Сравниваемые поля: `priceGel`, `priceUsd`, `currency`, `description`, `rooms`, `bedrooms`, `areaTotal`, `floor`, `floorsTotal` (принимаются), `photoCount` (только сравнение).
- Действия над существующей строкой — от `portal_publications.portal_account_id`; новые черновики — от учётки нажавшего.

## Снятые ответы (30.11.2026, jshome926)

- MyHome: `POST /v1/statements/drafts/create` (multipart) → `{result, data:{id}}`; `POST /v1/statements/drafts/delete/{id}` → `{data:{deleted:true}}`; `GET /v1/statements/drafts/{id}` (после удаления 404); фото `POST https://static-api-statements.tnet.ge/v1/files/upload-image` поля `image` + `type=1` → `{data:{id, url, hash, extension}}`. Из скриптов: `PUT /v1/statements/drafts/update/{id}`, `POST /v1/statements/create` → `data.data.uuid`, `PUT /v1/statements/update/{uuid}`, `GET /v1/statements/edit/{uuid}`.
- ss.ge: `create-draft` → `applicationId`; `GET get-draft` → объект черновика (`realEstateApplicationId`, `images`, `phoneNumbers`, …); **`DELETE /v1/RealEstate/delete-draft` с JSON `{"applicationId": N}`** → 200 (наш `POST` даёт 405); профиль и подтверждённые номера — как в `_ASSUMED.md` (сняты).

## Review Focus

1. Черновик не публикует: «Сохранить в черновик» ни при каком исходе не вызывает `statements/create` (MyHome) / `create-application` (ss.ge). → Task 2, 3.
2. Слот ss.ge занят чужим черновиком → отказ без перезаписи. → Task 3.
3. «Принять с портала» меняет только выбранные скалярные поля нашей копии, фото и адрес не трогает. → Task 4.
4. Двойное нажатие / два задания одного аккаунта не идут параллельно. → Task 4.
5. Учётку автора стёрли → действия над его объявлением недоступны с текстом, не 500. → Task 4, 6.

---

### Task 1: Данные, `PortalListing`, `PortalDiff`

**Files:** Create `database/migrations/2026_11_30_100000_add_draft_and_sync_to_portal_publications.php`, `app/Portals/PortalListing.php`, `app/Portals/PortalDiff.php`, tests `tests/Feature/Portals/PortalPublicationSyncSchemaTest.php`, `tests/Unit/Portals/PortalDiffTest.php`. Modify `app/Portals/PublicationStatus.php`, `app/Models/PortalPublication.php`.

**Interfaces — Produces:** колонки `draft_id`, `external_number`, `portal_state` jsonb, `synced_at`, `diff` jsonb, `action` (CHECK: `save_draft`, `publish`, `pull`, `push`, `delete_draft`); `PublicationStatus::Draft` (активный; CHECK и индекс `portal_publications_active` пересоздаются в миграции, `down()` переводит `draft` → `failed`); `final readonly class PortalListing { __construct(public string $status /* active|moderation|removed|draft */, public array $fields /* ключи — сравниваемые поля */, public int $photoCount, public ?string $number, public ?string $url) }`; `PortalDiff::between(ListingDraft $ours, PortalListing $portal): array` → `array<string, array{ours: mixed, portal: mixed}>` (числа сравниваются после нормализации: цена до 2 знаков, строки — trim и единые переводы строк); `PortalDiff::accept(ListingDraft $ours, PortalListing $portal, list<string> $fields): ListingDraft` (только разрешённые скалярные поля, прочие — исключение `InvalidArgumentException`).

- [ ] Тесты: схема (колонки, CHECK `action`, `draft` активен для индекса, откат); diff пуст при равных; цена 2073 vs 2200 → одна запись; описание с разными переводами строк — равны; `photoCount` попадает в diff, но `accept(['photoCount'])` — исключение; `accept(['priceGel'])` меняет только цену.
- [ ] RED → реализация → GREEN; migrate + rollback + migrate на dev-базе; analyse, Pint; коммит.

### Task 2: MyHome — черновик, публикация из черновика, чтение

**Files:** Modify `app/Portals/PortalClient.php`, `app/Portals/MyHome/{MyHomeClient,MyHomeMapper}.php`, fixtures `tests/Fixtures/portals/myhome/*` (+ `_ASSUMED.md`), `tests/Feature/Portals/MyHomeClientTest.php`.

**Interfaces — Produces (на `PortalClient`):** `saveDraft(ListingDraft $draft, ?string $draftId): string`; `deleteDraft(string $draftId): void`; `publishDraft(string $draftId, ListingDraft $draft): PublishedRef`; `fetch(string $externalId): PortalListing`. `publish()` = `saveDraft(null)` + `publishDraft`. **Consumes:** `PortalListing` (Task 1).

- [ ] Тесты: фото — multipart поля `image` и `type=1`, читается `data.id` / `data.url`; `saveDraft(null)` → `POST drafts/create`, возвращает `data.id`; `saveDraft('X')` → `PUT drafts/update/X`; `deleteDraft` → `POST drafts/delete/{id}`; `publishDraft` → `POST statements/create` (полное тело), читает `data.uuid`, затем `GET statements/edit/{uuid}` за номером и ссылкой (номер — поле из ответа; форма не снята → `_ASSUMED.md`, отсутствие номера не ошибка), затем удаляет черновик; ошибка create → черновик НЕ удаляется; `fetch(uuid)` → `PortalListing` (поля из `edit`, статус из `website status`/`is_active`/дат — по фикстуре, предположение в `_ASSUMED.md`); Review Focus 1: `saveDraft` ни при каком ответе не вызывает `statements/create`.
- [ ] RED → реализация (исправить старое: `file`→`image`+`type`, `data.id`→`data.uuid`) → GREEN; analyse; коммит.

### Task 3: ss.ge — черновик, публикация из черновика, чтение

**Files:** Modify `app/Portals/SsGe/{SsGeClient,SsGeMapper}.php`, fixtures `tests/Fixtures/portals/ssge/*`, `tests/Feature/Portals/SsGeClientTest.php`.

**Interfaces:** те же методы `PortalClient` (Task 2). `approvedPhones()` дополнительно отдаёт id: новый `approvedPhoneIds(): ?array` → `array<string, int>` (9 цифр → `userApprovedPhoneNumberId`).

- [ ] Тесты: `deleteDraft` → **`DELETE delete-draft` с JSON `{"applicationId": N}`** (исправить и `discardDraft`); `saveDraft(null)`: слот свободен → `create-draft` (+ фото) → id; слот занят **нашим** черновиком (id совпадает с `$draftId`) → обновление тем же `realEstateApplicationId`; слот занят **чужим** → `PortalRejected` с id занятого, ничего не пишется (Review Focus 2); в теле черновика `phoneNumbers[0]` содержит `userApprovedPhoneNumberId` номера агента (поле — предположение до живой проверки, `_ASSUMED.md`); `publishDraft` → `create-application` (outcome-unknown как сейчас); `fetch(id)` → `get-edit-application` → `PortalListing` (статус по полям ответа; форма из `_ASSUMED.md`); Review Focus 1.
- [ ] RED → реализация → GREEN; analyse; коммит.

### Task 4: `Publications` и задание `PortalAction`

**Files:** Create `app/Jobs/PortalAction.php`, `app/Notifications/PortalActionDone.php`, tests `tests/Feature/Portals/PublicationActionsTest.php`. Modify `app/Portals/Publications.php`, `app/Crm/Journal.php` (`PORTAL_DRAFT_SAVED`, `PORTAL_PULLED`, `PORTAL_PUSHED`, `PORTAL_ACCEPTED`, `PORTAL_DRAFT_DELETED`; `PORTAL_PUBLISHED` есть), `lang/*`.

**Interfaces — Produces:** `Publications::saveDraft(ListingPin $pin, User $user, Portal $portal, ListingDraft $draft): PortalPublication`; `::publish(PortalPublication $p, User $user): void`; `::pull(PortalPublication $p, User $user): void`; `::pushOurs(PortalPublication $p, User $user): void`; `::acceptPortal(PortalPublication $p, User $user, list<string> $fields): void` (синхронно, без портала); `::editOurs(PortalPublication $p, User $user, ListingDraft $draft): void` (синхронно); `::discardDraft(PortalPublication $p, User $user): void`. Каждое асинхронное ставит `PortalAction($publicationId, $action, $userId)`. `PortalAction::handle()` выполняет по `action` и пишет итог (`draft_id`, `external_id`, `external_number`, `external_url`, `portal_state`, `diff`, `synced_at`, статус), сбрасывает `action`. **Consumes:** Tasks 1–3, `PortalClients::for`, `PortalAccounts`.

- [ ] Тесты: права (`canManage`, чужой → `CrmForbidden`); новый черновик — учётка нажавшего, существующая строка — `portal_account_id` строки (тимлид на объявлении агента — аккаунт агента, журнал с тимлидом); учётка автора стёрта → `PortalRejected` с текстом (Review Focus 5); повторное действие, пока `action` не пуст → отказ «уже выполняется» (Review Focus 4); `WithoutOverlapping` по аккаунту в `middleware()`; `saveDraft` переиспользует `failed`/`removed`; `publish` без черновика — сначала черновик, потом публикация; `pull`: `removed` с портала → наш `removed`, `moderation` — пометка; diff сохраняется; `acceptPortal` меняет только выбранные поля (Review Focus 3); `editOurs` ставит пометку «наше изменено, не отправлено» (`diff` пересчитывается против `portal_state`); ошибки по таксономии; уведомление о результате.
- [ ] RED → реализация → GREEN; analyse; `docker compose restart horizon`; коммит.

### Task 5: «Наша публикация» в выдаче и карточке

**Files:** Modify `app/RealEstate/Listing.php` (`?string $externalId` из `external_id`), `app/Portals/Publications.php` (`ownedByUs(Listing $l): ?PortalPublication` — пара `source` ↔ портал, `external_id` ↔ `external_number`, только активные), места вывода карточки объявления в выдаче и `ListingView` (бейдж «наша публикация» со ссылкой на объект), `lang/*`, тесты `tests/Feature/Portals/OwnedListingTest.php`, `ListingTest`.

- [ ] Тесты: `Listing::fromApi` читает `external_id`; совпадение `myhome`+номер → бейдж; другой портал с тем же номером → нет; снятая публикация → нет.
- [ ] RED → реализация → GREEN; analyse; коммит.

### Task 6: Экран «Порталы» в карточке объекта

**Files:** Modify `app/Filament/Pages/ListingView.php`, Create `resources/views/filament/pages/listing-view/portals.blade.php`, `lang/*`, tests `tests/Feature/Portals/ListingViewPortalsTest.php`.

- [ ] Тесты (Livewire): секция видна, если объект в работе у смотрящего или он вправе вести (`canManage`); нет учётки → «Подключите … на странице „Мои порталы“»; «Сохранить в черновик» открывает окно (цена, валюта, описание без номеров собственника, фото — порядок/выбор, до 10) и ставит задание; состояния карточки по статусу/`action` (по эскизу спецификации); при `diff` — плашка со списком полей и кнопки «Отправить наше на портал» / «Принять с портала» (выбор полей); «Изменить» — только наша копия; «Удалить черновик» с подтверждением; `wire:poll.5s` пока есть `action`; Review Focus 5; три языка.
- [ ] RED → реализация → GREEN; analyse; Prettier; инспекции PhpStorm; visual-audit карточки на 375–1920; коммит.

### Task 7 (controller): живая проверка мышкой

- [ ] Под демо-агентом на `http://gshome.localhost:8088` (Playwright): объект в работе → «Сохранить в черновик» MyHome и ss.ge → дождаться «Черновик» → «Подтянуть данные» → скриншоты карточки. ss.ge: «Опубликовать» → страница объявления на `home.ss.ge` (скриншот) → удаление (снятие `change-application-status`) → «Подтянуть» показывает «снято на портале». MyHome: публикация только если снято тело удаления; иначе — удалить черновик. Все тестовые объявления удалены; записать находки в `_ASSUMED.md`, `14_`/`15_`.
