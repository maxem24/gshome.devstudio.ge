# Фикстуры MyHome: что снято, а что выдумано

Токенов и реальных номеров здесь нет, все значения вымышленные.

| файл | статус | что проверить спайком S3 |
|---|---|---|
| `auth.json` | форма снята (`data.access_token`, `data.refresh_token`), значения вымышленные | — |
| `edit.json` | форма снята (`data.statement`, 57 ключей PUT из docs/GSHome/14), доп. ключи `id`, `user_id`, `title` — предположение | какие ещё серверные ключи приходят; приходят ли `ka/en/ru` во всех трёх языках |
| `update.json` | **выдуман** | ответ `PUT /v1/statements/update/{id}`; клиент его не читает, только статус |
| `upload.json` | **выдуман** | ответ `upload-image`: ждём `data.image_id` и `data.url`; читает `MyHomeClient::imageFrom()` |
| `create.json` | **выдуман** | ответ `create`: ждём `data.id`; читает `MyHomeClient::createdIdFrom()`; ключ `token` в фикстуре нужен тесту очистки ответа |
| `cities.json` | **выдуман** | `GET /v1/locations/cities` (для `health()`): клиент смотрит только на статус 200 |
| `errors-422.json` | форма Laravel (`message`, `errors{поле: [текст]}`) — предположение | реальная форма 422 от create/update |

Также не снято: эндпоинт снятия объявления (`remove()` бросает исключение), адрес публичной
страницы объявления (клиент строит `https://www.myhome.ge/pr/{id}/`).
