<?php

namespace App\Portals\Exceptions;

/** Портал или защита перед ним не ответили (обрыв, 5xx, Cloudflare). Повтор позже может помочь. */
class PortalUnavailable extends PortalException {}
