<?php

namespace App\Crm\Exceptions;

/** Сделка уже закрыта: действие бессмысленно, а не запрещено. Остаётся CrmForbidden для старых обработчиков. */
class DealClosed extends CrmForbidden {}
