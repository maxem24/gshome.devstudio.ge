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
| `get-edit.json` | **выдумана**: плоский ответ; клиент берёт её целиком как основу тела правки (`subdistrictId`, `streetId`, `airConditioning`, `phoneNumbers`, `moderationBlockCategories` в фикстуре — для теста сохранности значений портала) | принимает ли сервер тело правки на основе ответа get-edit без переделки (документ 15 пишет, что нет: 400, нужен `model`, перечисления в другом формате) |
| `delete.json` | снято: пустая строка | — |
| `delete-draft.json` | **выдуман**: тело запроса `{"applicationId": N}` и ответ не снимались | эндпоинт, тело и ответ `POST /v1/RealEstate/delete-draft` |

Также не снято: ответ `Location<слово>` (поэтому `SsGeClient` не реализует `LocationSource`),
публичный адрес объявления (клиент строит `https://home.ss.ge/ka/udzravi-qoneba/{detailsUrl}`
по примеру из документа 15), текст блокировки в `change-application-status`.
