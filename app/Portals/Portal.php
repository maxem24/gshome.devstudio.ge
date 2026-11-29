<?php

namespace App\Portals;

/** Портал, на который публикуем. Значение — то, что хранится в базе и в config('portals.*'). */
enum Portal: string
{
    case MyHome = 'myhome';
    case SsGe = 'ssge';
}
