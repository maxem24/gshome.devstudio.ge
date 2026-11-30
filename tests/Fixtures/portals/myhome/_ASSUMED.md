# Фикстуры MyHome: что снято, а что выдумано

Токенов и реальных номеров здесь нет, все значения вымышленные.

| файл | статус | что проверить спайком S3 |
|---|---|---|
| `auth.json` | форма снята (`data.access_token`, `data.refresh_token`), значения вымышленные | — |
| `edit.json` | форма снята (`data.statement`, 57 ключей PUT из docs/GSHome/14), доп. ключи `id`, `user_id`, `title` — предположение | какие ещё серверные ключи приходят; приходят ли `ka/en/ru` во всех трёх языках |
| `update.json` | **выдуман** | ответ `PUT /v1/statements/update/{id}`; клиент его не читает, только статус |
| `upload.json` | **снят 30.11** (поля запроса `image` + `type=1`; ответ `data.id/url/hash/extension`), значения вымышленные | — |
| `create.json` | **частично**: `data.uuid` (из скриптов кабинета, запасной путь `data.data.uuid`); остальные ключи ответа выдуманы | живой ответ `statements/create`; читает `createdIdFrom()`; ключ `token` нужен тесту очистки |
| `draft-create.json`, `draft-delete.json` | **сняты 30.11** (`data.id` 24-hex; `data.deleted`), значения вымышленные | — |
| `draft-update.json` | **выдуман** | ответ `PUT drafts/update/{id}`; клиент читает только статус и возвращает переданный id. Тело — те же multipart-поля, что у create (кабинет для update объявлений шлёт JSON — формат черновика не проверен) |
| `cities.json` | **выдуман** | `GET /v1/locations/cities` (для `health()`): клиент смотрит только на статус 200 |
| `errors-422.json` | форма Laravel (`message`, `errors{поле: [текст]}`) — предположение | реальная форма 422 от create/update |

Также не снято: эндпоинт снятия объявления (`remove()` бросает исключение), адрес публичной
страницы объявления (клиент строит `https://www.myhome.ge/pr/{id}/`).

## Чтение (`fetch`) и номер для ссылки

- `data.statement.id` в ответе `GET edit/{uuid}` принят за числовой номер объявления (в `edit.json` он есть, но это предположение): из него строится `https://www.myhome.ge/pr/{id}/`. Нет числового `id` — `number` и `url` равны null, не ошибка; ссылка при публикации тоже null.
- Если `edit` после публикации недоступен (404/сбой), публикация всё равно считается успешной, url = null.
- Статус (`PortalListing::status`): снятых признаков нет. Предположено: `deleted_at` не пусто → `removed`; `is_active === false` → `moderation`; иначе `active`. Искать при следующем спайке: `status`/`website status`, `is_active`, даты публикации и окончания.
- Цена: `currency_id` 1 → `priceGel`, 2 → `priceUsd` (+ `currency`); `room_type_id`, `bedroom_type_id`, `floor`, `total_floors` приходят строками и приводятся к int; `ka.comment` → `description`.
