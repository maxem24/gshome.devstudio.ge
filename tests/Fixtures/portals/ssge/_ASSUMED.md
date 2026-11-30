# Фикстуры ss.ge: что снято, а что выдумано

Токенов, паролей и реальных номеров здесь нет, все значения вымышленные.

| файл | статус | что проверить |
|---|---|---|
| `csrf.json` | форма снята (`csrfToken`), значение вымышленное | — |
| `signin.json` | **выдуман**: тело 302 не читается, клиент идёт по заголовку `Location` | — |
| `login-page.html` | **выдуман по описанию** (две формы `Login` и `SendCode`, `returnUrl = ${returnUrl}`); скрытое поле `__RequestVerificationToken` — предположение | настоящая разметка страницы входа; есть ли anti-forgery поле |
| `login-ajax.json` | форма снята (`redirectUrl`), значение вымышленное | — |
| `session.json` | форма снята (`user`, `accessToken`, `idToken`), значения вымышленные | — |
| `get-draft-empty.json` | форма по описанию («500 Draft application not found»); приходит и как HTTP 500, и как HTTP 200 с `statusCode: 500` — клиент понимает оба | какой именно из двух |
| `get-draft-busy.json` | **выдуман**: занятый слот — любой 200 с телом | реальная форма занятого черновика |
| `create-draft.json` | форма снята (`applicationId`) | — |
| `upload-image.json` | форма снята (`imageId`, `fileName`, `fileUrl`) | — |
| `create-application.json` | форма снята частично (`application.success`, `detailsUrl`, `payment`); значения вымышленные | — |
| `get-edit.json` | **выдумана**: плоский ответ; тело правки клиент собирает в формате create-draft и берёт из ответа только ключи белого списка `SsGeMapper::EDIT_KEEP` (`subdistrictId`, `streetId`, `airConditioning` и др.), прочие телефоны и фото; `toilet`, `unknownNested`, `model` в фикстуре — для теста, что остальное отбрасывается (см. раздел ниже) | какие поля портала теряются при правке вне белого списка — снять живую правку |
| `profile.json` | **форма предположена**: документ 15 называет `userId` «из профиля», но сырой ответ не приведён; имя поля `userId` и строковый тип — предположение (клиент принимает и число) | настоящий ответ `GET /v1/Account/profile`: имя и тип поля с id пользователя |
| `approved-phones.json` | **форма предположена**: массив объектов `{phoneNumber, isMain, isApproved, …}` по полям `phoneNumbers` из тела объявления (документ 15); клиент также принимает массив под ключом `phoneNumbers`/`data`; номер вымышленный | настоящий ответ `user-approved-phone-number-list-with-phone-check`: обёртка, имя поля номера, фильтр по `isApproved` |
| `delete.json` | снято: пустая строка | — |
| `delete-draft.json` | **выдуман**: тело запроса `{"applicationId": N}` и ответ не снимались | эндпоинт, тело и ответ `POST /v1/RealEstate/delete-draft` |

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
