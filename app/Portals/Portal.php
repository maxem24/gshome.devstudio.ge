<?php

namespace App\Portals;

/** Портал, на который публикуем. Значение — то, что хранится в базе и ключ в PortalTables (там же его соответствие `myhome_ge` / `ss_ge` в API Real Estate). */
enum Portal: string
{
    case MyHome = 'myhome';
    case SsGe = 'ssge';
}
