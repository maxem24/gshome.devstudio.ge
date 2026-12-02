<?php

namespace App\Crm;

use App\Crm\Exceptions\CrmForbidden;
use Carbon\CarbonImmutable;

/** Срок договора аренды: начало и конец (даты без времени), конец строго позже начала. */
final readonly class Lease
{
    public CarbonImmutable $startsOn;

    public CarbonImmutable $endsOn;

    public function __construct(CarbonImmutable $startsOn, CarbonImmutable $endsOn)
    {
        $this->startsOn = $startsOn->startOfDay();
        $this->endsOn = $endsOn->startOfDay();
        if ($this->endsOn->lessThanOrEqualTo($this->startsOn)) {
            throw new CrmForbidden('Lease must end after it starts.');
        }
    }

    /** Срок анкеты: 6m и 1y считаются от начала, other требует свою дату конца. */
    public static function fromTerm(CarbonImmutable $start, string $term, ?CarbonImmutable $customEnd): self
    {
        return match ($term) {
            '6m' => new self($start, $start->addMonthsNoOverflow(6)),
            '1y' => new self($start, $start->addMonthsNoOverflow(12)),
            'other' => new self($start, $customEnd ?? throw new CrmForbidden('Custom lease end is required.')),
            default => throw new CrmForbidden('Unknown lease term.'),
        };
    }
}
