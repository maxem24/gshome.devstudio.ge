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

- **Снято 30.11.2026:** числового `id` в `edit` нет. Номер берётся из списка кабинета `GET /v1/users/statements?q=&order_by=update_date_desc&page=1&per_page=50` (поле `id` у записи с нашим `uuid`, `cabinet-list.json`). Поиск `q` находит по номеру, но не по uuid, поэтому страницы листаются до находки (не больше 20 по 50); не нашлась — `number` и `url` null, не ошибка. Ссылка `https://www.myhome.ge/pr/{id}/` — предположение.
- Если `edit` после публикации недоступен (404/сбой), публикация всё равно считается успешной, url = null.
- **Статус снят 30.11.2026** — из записи кабинета `website_status_id_by_website["2"].status_id` (справочник `users/statements/statuses`): 2 текущее и 6 истекает → `active`, 3 не оплачено → `unpaid`, 8 черновик → `draft`, 5/7/9 (заблокировано, истекло, выключено) → `removed`. Удалённое объявление: `edit` отвечает 404 → `removed`. Нет записи в кабинете — прежнее предположение по `edit`: `deleted_at` → `removed`, `is_active === false` → `moderation`, иначе `active`.
- **Удаление снято 30.11.2026** в кабинете: `POST /v1/statements/delete/` JSON `{"identificators": [<числовой id>]}` → `{"result": true, "data": {"deleted": true}}` (`delete.json`).
- Цена: `currency_id` 1 → `priceGel`, 2 → `priceUsd` (+ `currency`); `room_type_id`, `bedroom_type_id`, `floor`, `total_floors` приходят строками и приводятся к int; `ka.comment` → `description`.

- **`yard_area` (площадь участка дома)** — имя поля предположено по фильтру поиска MyHome (`yard_area_from/to`). Проверить чтением `edit/{uuid}` после публикации дома.
