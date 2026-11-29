<?php

namespace App\Portals\Exceptions;

use RuntimeException;

/** Любая ошибка работы с порталом. В тексте нет паролей, токенов и заголовков авторизации. */
class PortalException extends RuntimeException {}
