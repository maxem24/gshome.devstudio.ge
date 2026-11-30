<?php

/*
 * Соответствия «slug Real Estate → id MyHome». Таблицы ЧАСТИЧНЫЕ, до спайка S4: сюда записаны только
 * id, которые есть в спецификации и docs/GSHome/14_API_листингов_myhome.md. Неизвестного значения здесь
 * нет намеренно — PortalTables::id() вернёт null, и окно публикации попросит агента выбрать.
 */
return [
    // 1 продажа, 2 аренда (в документе 14 есть и другие: 3 залог, 7 посуточно — они нам не нужны)
    'deal_types' => ['sale' => 1, 'rent' => 2],
    // публикуется любой тип, у которого здесь есть id; пока id известен только у квартиры
    'property_types' => ['apartment' => 1],
    'cities' => ['tbilisi' => 1],
    // condition_id 1–8; расшифрован только «белый каркас» = 5
    'conditions' => ['white_frame' => 5],
    // status_id: 1 старое, 2 новое, 3 строится
    'building_statuses' => ['old_building' => 1, 'new_building' => 2, 'under_construction' => 3],
    'currencies' => ['GEL' => 1, 'USD' => 2],
    // parameters[] — id удобств из GET /v1/statements/statement-parameters; в документах их пока нет
    'amenities' => [],
];
