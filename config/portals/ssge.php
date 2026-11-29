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
    // state: 16 — «новый ремонт»; остальные не сняты
    'conditions' => ['newly_renovated' => 16],
    // status: 453 — «старое строение»; остальные не сняты
    'building_statuses' => ['old_building' => 453],
    // currencyId: 1 — лари; id доллара не снят
    'currencies' => ['GEL' => 1],
    // у ss.ge удобства — булевы поля тела (airConditioning, balcony, …); имена полей по slug не сняты
    'amenities' => [],
];
