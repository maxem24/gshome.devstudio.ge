<?php

/*
 * Соответствия «slug Real Estate → id ss.ge». Таблицы ЧАСТИЧНЫЕ, до спайка S4: сюда записаны только
 * id, которые есть в docs/GSHome/15_API_ss.ge.md. Неизвестного значения здесь нет намеренно —
 * PortalTables::id() вернёт null, и окно публикации попросит агента выбрать.
 */
return [
    // realEstateDealTypeId: 1 — аренда помесячно; id продажи не снят
    'deal_types' => ['rent' => 1],
    // realEstateTypeId: 5 — квартира
    'property_types' => ['apartment' => 5],
    'cities' => ['tbilisi' => 95],
    // state: коды сверены Real Estate по полю state карточек ss.ge (SiteFilterMap, 13.11.2026); белого плюса нет
    'conditions' => [
        'newly_renovated' => 16, 'renovated' => 15, 'needs_renovation' => 10, 'old_renovation' => 12,
        'renovation_in_progress' => 11, 'white_frame' => 9, 'black_frame' => 8, 'green_frame' => 35,
    ],
    // status: 453 — «старое строение»; остальные не сняты
    'building_statuses' => ['old_building' => 453],
    // currencyId: 1 — лари; id доллара не снят
    'currencies' => ['GEL' => 1],
    // у ss.ge удобства — булевы поля тела (airConditioning, balcony, …); имена полей по slug не сняты
    'amenities' => [],
];
