# Сроки хранения, этап 1 (без удаления) — план реализации

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** GS Home считает сроки, проверяет объекты на сайтах, спрашивает агента с тимлидом и показывает владельцу, что было бы удалено. Ничего не удаляет.

**Architecture:** Дату действия ведёт одна точка — `Journal::record`. Команда по расписанию находит просроченное, задание проверяет сайт, вопрос живёт строкой `retention_checks`. Всё за режимом `off / report / ask`, после выкладки — `off`.

**Tech Stack:** Laravel 13, Filament 5, PostgreSQL 17, Horizon, PHPUnit 12, Larastan 5.

**Spec:** `docs/superpowers/specs/2026-12-21-data-retention-design.md`

## Global Constraints

- Раздел «Уточнения» спеки подтверждён Максом 21.12.2026.
- Ни одного `delete`/`forceDelete` по клиентам, объектам, участиям, сделкам. Включение удаления — этап 2.
- Сроки: арендатор 14 дней; покупатель, аренда, продажа — 1 месяц (`addMonthNoOverflow`). На ответ — до конца второго дня после вопроса. «Напомните через день» — не больше 3 раз подряд.
- Пояс — `config('crm.timezone')`. Границы дат в SQL — только `->toIso8601String()`, без `->utc()`.
- `last_activity_at` не менять: на ней «застывшие» и сортировка «Моих объектов».
- Тесты — через `RealEstateFake`: локальный `.env` смотрит в боевой Real Estate.
- Имя и телефон клиента не пишем в уведомления, журнал и Telegram — только ссылка на карточку.
- Тексты — `gshome.retention.*` и `telegram.retention.*` в `lang/{ru,en,ka}`.
- Вопросы открываются с 10:00 до 20:00; напоминания — первый тик после 12:00 того же дня.

## Review Focus

1. Два запуска команды одновременно: один вопрос и одно уведомление человеку → Task 4, Task 5.
2. Сборщик выключен неделю: объект не уходит на проверку и не называется снятым → Task 3.
3. Объект на проверке, а агент его правит, открывает сделку или назначает показ: возвращается без нажатия ответа → Task 4.
4. Старая кнопка Telegram, когда вопрос уже закрыт или объект передан другому: «вопрос уже закрыт» или отказ, срок не меняется → Task 6.
5. В одном объекте два агента: ответ одного не продлевает срок другого → Task 4.

## Файлы

| Файл | За что отвечает |
|---|---|
| `app/Retention/RetentionMode.php` | режим и день включения |
| `app/Retention/RetentionClock.php` | событие журнала → чей срок начинается заново |
| `app/Retention/RetentionPolicy.php` | срок, защита |
| `app/Retention/SiteState.php`, `app/Jobs/CheckRetentionSite.php` | проверка объекта на сайтах |
| `app/Retention/RetentionChecks.php`, `app/Models/RetentionCheck.php` | открыть вопрос, ответить, закрыть |
| `app/Retention/RetentionRecipients.php`, `app/Notifications/RetentionQuestion.php` | кому и что пишем |
| `app/Console/Commands/RetentionRun.php`, `RetentionModeCommand.php` | расписание и включение |
| `app/Telegram/RetentionCallback.php` | кнопки ответа |
| `app/Filament/Pages/RetentionPage.php` | страница «Проверка» и отчёт владельца |

---

### Task 1: Дата действия

**Files:**
- Create: миграция `add_retention_touched_at` (`listing_pins`, `clients`: `retention_touched_at timestamptz null`; `clients.retention_touched_by` → `users`, null on delete), `app/Retention/RetentionClock.php`
- Modify: `app/Crm/Journal.php`, `app/Crm/Pins.php` (`savePreferences`)
- Test: `tests/Feature/Retention/RetentionClockTest.php`

**Interfaces:**
- Produces: `RetentionClock::onJournal(string $event, ?Model $subject, array $properties, ?User $causer, CarbonInterface $at): void`; `RetentionClock::touch(ListingPin|Client $record, ?User $by, CarbonInterface $at): void` — дату назад не двигает.

События:

| Чей срок | События |
|---|---|
| участие | `PIN_TAKEN`, `PIN_AGREEMENT_SAVED`, `PIN_REGISTER_EDITED`, `PIN_TRANSFERRED`; `OBJECT_EXCLUSIVE_SET/UNSET` (по `listing_pin_id`); `PORTAL_PUBLISH_REQUESTED`, `PORTAL_DRAFT_SAVED`, `PORTAL_EDITED`, `PORTAL_REMOVED` (участие публикации) |
| клиент | `CLIENT_CREATED`, `CLIENT_UPDATED`, `CLIENT_SAME_PERSON_CONFIRMED`, `CLIENT_PHONE_REASSIGNED`, `CLIENT_EXCLUSIVE_SET/UNSET`, `RESTORED` |
| участие и клиент сделки | `DEAL_OPENED`, `DEAL_STAGE_CHANGED`, `DEAL_INTAKE_CHANGED`, `DEAL_LEASE_CHANGED`, `DEAL_PARTNER_SET/REMOVED`, `DEAL_LOST`, `DEAL_WON`, `VIEWING_SCHEDULED/RESCHEDULED/OUTCOME` |

Событие без автора не считается. Всё, чего нет в таблице, не считается.

- [ ] **Step 1:** Тест с провайдером по каждой строке таблицы: `travelTo('2026-12-21 21:30 Asia/Tbilisi')`, действие через сервис (`Pins`, `Deals`, `Viewings`, `ClientLookup`) → `retention_touched_at` равна этому времени. Отдельно: `test_opening_a_card_and_refreshing_do_not_touch` (`LISTING_VIEWED`, `LISTING_REFRESH_STARTED`), `test_event_without_author_does_not_touch` (`LEASE_EXPIRING`), `test_saving_preferences_touches_the_pin`, `test_last_activity_at_is_not_changed_by_register_edit`.
- [ ] **Step 2:** `docker compose run --rm test php artisan test --filter RetentionClockTest` → FAIL: нет колонки.
- [ ] **Step 3:** Миграция, `RetentionClock`, вызов из `Journal::record` в той же транзакции. `savePreferences` сейчас в журнал не пишет: звать `touch()` напрямую при реальном изменении.
- [ ] **Step 4:** Тот же фильтр и `--filter 'JournalTest|PinsTest|DealsTest|CrmDemoSeederTest'` → PASS.
- [ ] **Step 5:** `git commit -m "feat(retention): one clock for people's actions"`

### Task 2: Срок и защита

**Files:**
- Create: `config/retention.php` (`tenant_days` 14, `max_snoozes` 3, `site_checks_per_run` 3, `site_retry_hours` 6, `site_checked_fresh_hours` 24), `app/Retention/RetentionMode.php`, `RetentionPolicy.php`, `app/Console/Commands/RetentionModeCommand.php`; миграция: `listing_objects.site_updated_at timestamptz null`
- Test: `tests/Feature/Retention/RetentionPolicyTest.php`

**Interfaces:**
- Consumes: `retention_touched_at` (Task 1).
- Produces:
  - `RetentionMode::current(): string` (`off|report|ask`), `RetentionMode::askedSince(): ?CarbonImmutable`, `RetentionMode::set(string $mode): void`
  - `RetentionPolicy::dueAt(ListingPin|Client $r, ?CarbonImmutable $notBefore): ?CarbonImmutable` — `null`: срока нет
  - `RetentionPolicy::needsTag(Client $c): bool`
  - `RetentionPolicy::protections(ListingPin|Client $r): list<string>` из `deal`, `agreement`, `exclusive`, `viewing`, `publication`
  - `retention:mode {off|report|ask}`

Начало срока участия — `max(retention_touched_at ?? last_activity_at, object.site_updated_at, notBefore)`; клиента — `max(retention_touched_at ?? updated_at, notBefore)`. Клиент без метки получает срок арендатора и `needsTag = true`; только `seller`/`landlord` — `null`.

- [ ] **Step 1:** Тесты сроков от 21.12 21:30: арендатор → 04.01 21:30; покупатель, обе метки, аренда, продажа → 21.01 21:30; `site_updated_at` позже действия сдвигает срок; `notBefore` позже обоих побеждает; от 31.01 → 28.02.
- [ ] **Step 2:** Тесты защиты: сделка `open` и `won` → `deal`; `lost` и `unavailable` → пусто; `agreed_at` → `agreement`; `exclusive_at` или `probation_until` ≥ сегодня → `exclusive`; показ в будущем без итога → `viewing`, прошедший или мягко удалённый → пусто; публикация `queued|publishing|published|unknown` → `publication`, `draft|failed|removed` → пусто.
- [ ] **Step 3:** Тест режима: по умолчанию `off`; первый `ask` пишет `asked_since`; `off` и снова `ask` дня не меняет; неизвестный режим — ошибка команды.
- [ ] **Step 4:** Фильтр `RetentionPolicyTest` → FAIL. Реализация. → PASS.
- [ ] **Step 5:** `git commit -m "feat(retention): terms, protections and mode"`

### Task 3: Проверка на сайтах

**Files:**
- Create: `app/Retention/SiteState.php`, `app/Jobs/CheckRetentionSite.php`; миграция: `listing_objects.site_state varchar null`, `site_checked_at timestamptz null`, `site_attempted_at timestamptz null`
- Modify: `app/RealEstate/Listing.php` (`sortAt: ?Carbon` из `sort_at`), `tests/Support/RealEstateFake.php`
- Test: `tests/Feature/Retention/CheckRetentionSiteTest.php`

**Interfaces:**
- Produces: `enum SiteState: string { Active='active'; Removed='removed'; Unknown='unknown'; }`; `SiteState::fromRefresh(ListingRefresh $r): self`; `CheckRetentionSite::dispatch(int $objectId)`.

`PollListingRefresh` не использовать: он шлёт человеку «данные собраны». Задание само ставит проверку, опрашивает её с `release()` не дольше 15 минут и пишет итог на объект. `site_checked_at` меняют только `active` и `removed`, `site_attempted_at` — любой исход.

- [ ] **Step 1:** Тест `fromRefresh`: `done`, `truncated=false`, `listing.status` и все `items[].status` = `inactive`, исходы без `failed`/`pending` → `Removed`; одна копия `active` → `Active`; `stale`, копия `failed` или `pending`, `truncated=true` при снятых остальных → `Unknown`.
- [ ] **Step 2:** Тесты задания: `active` пишет `site_updated_at` из `sort_at`, назад дату не двигает; 404, 429, 503 `refresh_busy`, сбой сети → `unknown`, прежний `site_checked_at` цел; `ListingInfoCollected` никому не ушло.
- [ ] **Step 3:** Фильтр → FAIL. Реализация. → PASS вместе с `--filter RealEstateClientTest`.
- [ ] **Step 4:** `git commit -m "feat(retention): check the object on the sites before asking"`

### Task 4: Вопрос, ответ, возврат

**Files:**
- Create: `app/Models/RetentionCheck.php`, `app/Retention/RetentionChecks.php`; миграция: таблица `retention_checks`, `listing_pins.review_since timestamptz null`
- Modify: `app/Retention/RetentionClock.php`, `app/Crm/Journal.php` (`RETENTION_ASKED`, `RETENTION_ANSWERED`, `RETENTION_EXPIRED`), `app/Crm/CrmDemo.php` (стирать вопросы по демо-записям)
- Test: `tests/Feature/Retention/RetentionChecksTest.php`

`retention_checks`: `id, subject_type (pin|client), subject_id, status (waiting|gone|expired|closed), site_state, needs_tag, protections jsonb, snoozes, asked_at, answer_by, answered_by, answered_at, closed_reason, timestamps`. Частичный уникальный индекс `(subject_type, subject_id) WHERE status <> 'closed'`.

**Interfaces:**
- Consumes: `RetentionPolicy`, `SiteState`, `RetentionClock::touch`.
- Produces:
  - `RetentionChecks::open(ListingPin|Client $r): ?RetentionCheck` — условия перечитываются под блокировкой; `null`, если срок сдвинулся или вопрос уже есть
  - `RetentionChecks::answer(RetentionCheck $c, string $answer, User $by): void`, ответы `still|snooze|gone`
  - `RetentionChecks::canAnswer(RetentionCheck $c, User $by): bool` и `canSnooze(...)`
  - `RetentionChecks::expireDue(): int`; `RetentionCheck::isCandidate(): bool`
  - исключения `RetentionClosed`, `CrmForbidden`

Блокировки: объект → участие → вопрос. `answer_by` — 23:59:59 второго дня после вопроса. `snooze` ставит `answer_by` на конец завтрашнего дня.

- [ ] **Step 1:** Тесты открытия: у объекта без защиты ставится `review_since`, статус и индекс участия прежние, публикация управляема; у клиента и у защищённого объекта отметки нет; второй `open` → `null` и одна строка.
- [ ] **Step 2:** Тесты ответов: `still` закрывает вопрос, снимает отметку и начинает срок заново; `snooze` трижды проходит, четвёртый у агента → `CrmForbidden`, у тимлида `still` и `gone` работают; `gone` → статус `gone`, запись на месте; посторонний агент → `CrmForbidden`; закрытый вопрос → `RetentionClosed`.
- [ ] **Step 3:** Тесты возврата действием: правка реестра, сделка или показ закрывают вопрос с `closed_reason=activity` и снимают отметку; то же после `expired`; у второго агента того же объекта вопрос остаётся; передача, снятие участия, закрытие объекта и архивация клиента закрывают вопрос и снимают отметку; склейка объектов вопрос не теряет.
- [ ] **Step 4:** Тесты молчания: после `answer_by` → `expired`; `isCandidate()` истинно у клиента и у объекта с `removed`, ложно при `active`, `unknown`, `needs_tag`, а также при защите, появившейся за эти 2 дня. `isCandidate()` у `gone` истинно, если нет защиты.
- [ ] **Step 5:** Фильтр → FAIL. Реализация. → PASS вместе с `CrmDemoSeederTest`.
- [ ] **Step 6:** `git commit -m "feat(retention): questions, answers and return from review"`

### Task 5: Расписание и уведомления

**Files:**
- Create: `app/Retention/RetentionRecipients.php`, `app/Notifications/RetentionQuestion.php`, `app/Console/Commands/RetentionRun.php`; миграция: `retention_notices (retention_check_id, user_id, kind, sent_on)`, уникальная по всем четырём
- Modify: `routes/console.php`, `lang/*`
- Test: `tests/Feature/Retention/RetentionRunTest.php`

**Interfaces:**
- Produces: `RetentionRecipients::for(RetentionCheck $c): Collection<int, User>`; `retention:run`.

Адресаты: держатель участия; у клиента — агенты и партнёры открытых сделок, иначе `retention_touched_by`, иначе создатель. К каждому — тимлид, без него владелец компании, как в `Deals::leaseRecipients`: общую часть вынести, а не копировать.

`retention:run` каждые 10 минут, `withoutOverlapping`:
1. `off` — ничего. `report` — раз в сутки обновить `site_updated_at` из карточек (GET, без проверок сборщиком).
2. `ask` — поставить до 3 проверок сайта объектам, чей срок выйдет в ближайшие сутки и чья проверка старше 24 ч; после `unknown` — не раньше чем через 6 ч.
3. Открыть вопросы просроченным. Объекту нужна проверка `active` или `removed` не старше 24 ч.
4. В 12:00 — напоминания в первый и второй день после вопроса; после `snooze` — на следующий день.
5. `expireDue()`.

- [ ] **Step 1:** Сквозной тест по времени: взятие 21.12 21:30, `ask` в тот же день. 21.01 до 21:30 тихо; 22.01 10:00 — вопрос агенту и тимлиду; 23.01 и 24.01 12:00 — по одному напоминанию; 25.01 00:00 — `expired`. Каждый тик запускается дважды — уведомлений не прибавляется. Все записи в базе целы.
- [ ] **Step 2:** Тесты: обновление на сайте за день до срока — вопроса нет; `unknown` — вопроса нет, повтор через 6 ч; 10 просроченных — 3 проверки за запуск; пропущенный тик 12:00 догоняется в 12:10; ответ отменяет напоминания; `off` и `report` не пишут людям и не ставят `review_since`; старая запись при включении — отсчёт с дня включения.
- [ ] **Step 3:** Тесты адресатов: агент заблокирован — только тимлид; тимлида нет — владелец компании; клиент без сделок — последний работавший с ним; повторов нет.
- [ ] **Step 4:** Тест текстов на трёх языках: «Снято на ss.ge и не обновлялось, перепроверьте» для `removed`; «выберите метку» для `needs_tag`; вопрос «снимать ли объявление» для защиты `publication`; имени и телефона клиента нет.
- [ ] **Step 5:** Фильтр → FAIL. Реализация. → PASS вместе с `--filter 'LeaseExpiryTest|ViewingRemindersTest'`.
- [ ] **Step 6:** `git commit -m "feat(retention): schedule, reminders and recipients"`

### Task 6: Кнопки в Telegram

**Files:**
- Create: `app/Telegram/RetentionCallback.php`
- Modify: `app/Telegram/UpdateHandler.php`, `app/Notifications/RetentionQuestion.php`
- Test: `tests/Feature/Telegram/RetentionCallbackTest.php`

**Interfaces:**
- Consumes: `RetentionChecks::answer`, `canSnooze`.
- Produces: `callback_data` `rt:{check_id}:{still|snooze|gone}`. `UpdateHandler` выбирает обработчик по префиксу; `vo:` и неизвестное — прежнему `OutcomeCallback`.

- [ ] **Step 1:** Тесты: три ответа записываются; закрытый вопрос → «вопрос уже закрыт», срок прежний; непривязанный и посторонний → отказ; после 3 откладываний кнопки `snooze` у агента нет; отложенное в очереди сообщение по закрытому вопросу не уходит; `vo:` работает как раньше.
- [ ] **Step 2:** Фильтр → FAIL. Реализация. → PASS вместе с `OutcomeCallbackTest`.
- [ ] **Step 3:** `git commit -m "feat(retention): answer from Telegram"`

### Task 7: Страница «Проверка» и отчёт

**Files:**
- Create: `app/Filament/Pages/RetentionPage.php` (slug `retention`), её Blade-шаблон
- Modify: `app/Filament/Pages/MyObjects.php`, `app/Crm/Matching.php`, `app/Crm/Register.php` и страница реестра (пометка), `ListingView` и `ViewClient` (баннер с ответами), `lang/*`
- Test: `tests/Feature/Retention/RetentionPageTest.php`

Агент видит свои вопросы, тимлид и владелец — по `OrgAccess::visibleUsers`. Отчёт — только владельцу группы: «Ушло бы на вопрос», «Было бы удалено», «Защищено (чем)», «Нет метки», «Сайт не ответил». В `report` он считает по настоящим датам, без дня включения, и говорит об этом на экране. Отдельной строкой — число закрытых участий и объектов: их срок решается на этапе 2.

- [ ] **Step 1:** Тесты: агент не видит чужое; ответы вызывают `RetentionChecks`; объект на проверке ушёл из «Моих объектов» и подбора, но есть в реестре с пометкой и открывается; отчёт агенту и тимлиду недоступен; открытие отчёта не меняет ни одной строки; у клиента без метки ответ `still` требует выбрать метку.
- [ ] **Step 2:** Фильтр → FAIL. Реализация. → PASS вместе с `--filter 'RegisterTest|MatchingTest|MyObjects'`.
- [ ] **Step 3:** Посмотреть в браузере (`http://gshome.localhost:8088`): агент, тимлид, владелец; 375 и 1440 px.
- [ ] **Step 4:** `git commit -m "feat(retention): review page and owner's report"`

### Task 8: Документация и выкладка

**Files:** Create `docs/GSHome/21_Сроки_хранения.md`; Modify `02_Решения.md` (отменяет «Ничего не удаляется» и «Журнал не правится», обе от 25.10.2026, с этапа 2), `10_…`, `11_CRM_альфа.md`, `17_Telegram.md`, `00_Навигатор.md`, `CLAUDE.md`

- [ ] **Step 1:** Документы; инспекции PhpStorm по изменённым файлам; `bin/ship.sh` → «ЧИСТО».
- [ ] **Step 2:** Ревью ветки свежим агентом: спека, Review Focus, поиск любых удалений.
- [ ] **Step 3:** PR, слияние и `bin/deploy.sh` — с согласия Макса. Режим на проде остаётся `off`.
- [ ] **Step 4:** `retention:mode report` на проде — с согласия Макса; показать ему отчёт. `ask` — следующим отдельным решением.
- [ ] **Step 5:** `TASK-data-retention.md` удалить после этапа 2.
