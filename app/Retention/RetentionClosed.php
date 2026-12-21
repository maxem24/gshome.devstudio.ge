<?php

namespace App\Retention;

use RuntimeException;

/** Вопрос уже закрыт: ответили, поработали с записью или её больше нет. */
final class RetentionClosed extends RuntimeException {}
