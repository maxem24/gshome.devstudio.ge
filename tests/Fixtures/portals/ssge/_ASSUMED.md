# Фикстуры ss.ge: что снято, а что выдумано

Токенов, паролей и реальных номеров здесь нет, все значения вымышленные.

| файл | статус | что проверить |
|---|---|---|
| `csrf.json` | форма снята (`csrfToken`), значение вымышленное | — |
| `signin.json` | **выдуман**: тело 302 не читается, клиент идёт по заголовку `Location` | — |
| `login-page.html` | **снята с живого сайта 30.11.2026** (формы страницы `account.ss.ge/ka/account/login`, скрипты убраны): 10 форм, у трёх `action="Login"` — относительный адрес без косой черты; по паролю — первая (`userName`, `password`), две другие — вход по коду; anti-forgery поля нет; `returnUrl = ${returnUrl}` | — |
| `login-ajax.json` | форма снята (`redirectUrl`), значение вымышленное | — |
| `session.json` | форма снята (`user`, `accessToken`, `idToken`), значения вымышленные | — |
| `get-draft-empty.json` | форма по описанию («500 Draft application not found»); приходит и как HTTP 500, и как HTTP 200 с `statusCode: 500` — клиент понимает оба | какой именно из двух |
| `get-draft-busy.json` | **выдуман**: занятый слот — любой 200 с телом | реальная форма занятого черновика |
| `create-draft.json` | форма снята (`applicationId`) | — |
| `upload-image.json` | форма снята (`imageId`, `fileName`, `fileUrl`) | — |
| `create-application.json` | форма снята частично (`application.success`, `detailsUrl`, `payment`); значения вымышленные | — |
| `get-edit.json` | **выдумана**: плоский ответ; тело правки клиент собирает в формате create-draft и берёт из ответа только ключи белого списка `SsGeMapper::EDIT_KEEP` (`subdistrictId`, `streetId`, `airConditioning` и др.), прочие телефоны и фото; `toilet`, `unknownNested`, `model` в фикстуре — для теста, что остальное отбрасывается (см. раздел ниже) | какие поля портала теряются при правке вне белого списка — снять живую правку |
| `profile.json` | **снята с живого ss.ge 30.11.2026** (значения фейковые): `GET /v1/Account/profile` → объект с `userId` (строка), `type`, `contactName`, `phoneNumber`, `phoneNumberConfirmed`, `email`, `agency*`, `balance`, `isPremium` и др. | — |
| `approved-phones.json` | **снята с живого ss.ge 30.11.2026** (значения фейковые): `{httpCode, userMessage, userApprovedPhoneNumbers: [{userApprovedPhoneNumberId, phoneNumber, hasViber, hasWhatsapp, isMain}]}`; поля `isApproved` нет — в списке только подтверждённые | — |
| `delete.json` | снято: пустая строка | — |
| `delete-draft.json` | не используется: снято 30.11.2026 — `DELETE /v1/RealEstate/delete-draft` с JSON `{"applicationId": N}` → 200, пустое тело (POST → 405, DELETE без тела → 400); тесты отвечают `''` | — |
| `get-draft-ours.json`, `get-draft-foreign.json` | форма снята 30.11.2026 (ключ `realEstateApplicationId`, `images`, `phoneNumbers`), значения фейковые; **`images[]` внутри — предположение** по `get-edit-application` (`applicationImageId`, `fileName`) | живой get-draft с загруженными фото: ключи элементов `images` |

Также не снято: ответ `Location<слово>` (поэтому `SsGeClient` не реализует `LocationSource`),
публичный адрес объявления (клиент строит `https://home.ss.ge/ka/udzravi-qoneba/{detailsUrl}`
по примеру из документа 15), текст блокировки в `change-application-status`.

## Тело правки (`create-edit-application`): белый список, предположение

Документ 15: сырой ответ `get-edit-application` сервер не принимает (400, поля-перечисления вроде `toilet` в другом
формате, требует `model`). Поэтому тело правки собирается в формате create-draft: поля из черновика, плюс из ответа
только `SsGeMapper::EDIT_KEEP` (`subdistrictId`, `streetId`, `streetNumber`, `subway_station`, `park`, `pharmacy`,
`school`, `supermarket` и булевы `airConditioning`, `balcony`; перенос только при простом типе и если черновик ключ не
задаёт), прочие телефоны в формате `{hasViber, hasWhatsapp, isApproved, isMain, phoneNumber}`, фото в формате
`{applicationImageId, fileName, isMain, is360, orderNo, imageRotation}`, `isEdit: true`. Всё остальное из ответа
(перечисления, вложенные объекты, неизвестные ключи, `model`) отбрасывается. Почему: короткое тело (основные поля +
`isEdit`) документ 15 подтверждает, а объём сохраняемого — наше предположение. Фикстура `get-edit.json` для теста
содержит `toilet` (объект), `unknownNested`, `model`. Проверить живой правкой: какие ещё булевы удобства есть у ss.ge
и не затирает ли сервер не переданные поля.

## Черновик, публикация из черновика, чтение (Task 3, 30.11.2026)

- **Телефон в черновике.** Вживую после `create-draft` с нашим номером `phoneNumbers` в get-draft пришёл пустым. Теперь
  шлём `phoneNumbers[0] = {hasViber:false, hasWhatsapp:false, isApproved:true, isMain:true, phoneNumber, userApprovedPhoneNumberId}`;
  `userApprovedPhoneNumberId` берётся из `approvedPhoneIds()` (поле и `isMain:true` — предположение). **Проверить на
  следующем живом черновике:** что `phoneNumbers` в get-draft теперь не пуст. В `toEditBody` наш номер уходит с `isMain:false`
  (как раньше), id там не передаётся.
- **`publishDraft`**: фото берутся из `images` ответа get-draft (форма предположена, см. выше) и отправляются как в
  `create-application`; `create-draft` и `upload-image` не вызываются.
- **`saveDraft` поверх своего черновика**: `create-draft` с тем же `realEstateApplicationId` перезаписывает черновик (по
  спеке), фото заливаются заново. Что сервер при этом делает со старыми фото (заменяет или дублирует) — не снято.
- **`fetch`** (`get-edit-application?applicationId=N&isEdit=true`): поля `price`, `priceUsd`, `currencyId`, `rooms`,
  `bedrooms`, `totalArea`, `floor`, `floors`, `descriptionGe`, `images`, `detailsUrl`, `applicationStatus` — форма
  предположена. Коды `applicationStatus` **сняты вживую 30.11.2026** (с `isEdit=true`): опубликованное — 0 → `active`, чистый черновик `create-draft` — 6 → `draft`, 3 → `removed`; нет кода или любой другой (в т. ч. 1) → `draft`, чтобы «Подтянуть данные» не перевело `unknown` в `published`. Без `isEdit` тот же запрос отдаёт код черновика правки (6) — для сверки не годится. Валюта читается только если `currencyId` есть в таблице `currencies` ss.ge из Real Estate
  (`GET /dictionaries/portal-codes`): `price` без известной валюты не читается; `priceUsd` берётся отдельным ключом. Нечисловые значения
  пропускаются. **Проверить:** живой ответ по опубликованному, удалённому и находящемуся на модерации объявлению.

- **Дом (снято 30.11.2026):** без `areaOfHouse`/`areaOfYard` `create-application` отвечает success, но заявка остаётся черновиком (`applicationStatus` 6, слот занят). С ними — статус 0, видно на сайте. Поэтому после публикации клиент читает статус и на 6 отказывает.

## create-application-paid.json (18.12.2026)

Собран по выводу сессии Real Estate о живой публикации 37719856 через сборщика (тело целиком не сохранилось): сверх бесплатного лимита оплата прошла с баланса (0.4 → 0.3), `payment.success = true`, `data.notEnoghBalance = false`. id и detailsUrl заменены на тестовые.
