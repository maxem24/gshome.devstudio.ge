<?php

namespace App\Portals\Exceptions;

/** Портал не пустил: неверный логин или токен не принят даже после повторного входа. Повтор не поможет. */
class PortalAuthFailed extends PortalException {}
