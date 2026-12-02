<?php

namespace App\Portals\Exceptions;

/** Слот черновика ss.ge (один на аккаунт) занят не нашим черновиком: не перезаписываем, агент разбирается в кабинете. */
class PortalSlotBusy extends PortalRejected
{
    /** @param  ?int  $applicationId  заявка, занявшая слот; null — портал не назвал её id */
    public function __construct(public readonly ?int $applicationId)
    {
        parent::__construct($applicationId === null ? 'draft slot busy' : "draft slot busy: application {$applicationId}");
        $this->withKey('gshome.portals.action.ssge_slot_busy');
    }
}
