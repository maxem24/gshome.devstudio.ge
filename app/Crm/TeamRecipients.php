<?php

namespace App\Crm;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Collection;

/** Кому писать о работе агента: сам агент, если работает, и его тимлид; нет тимлида — владельцы компании. */
final class TeamRecipients
{
    /**
     * @param  iterable<User>  $people
     * @return Collection<int, User> без повторов
     */
    public static function for(iterable $people): Collection
    {
        /** @var Collection<int, User> $found */
        $found = new Collection;
        foreach ($people as $person) {
            if ($person->isWorking()) {
                $found->push($person);
            }
            $lead = $person->team_lead_id === null ? null : $person->teamLead;
            $found = $lead !== null && $lead->isWorking()
                ? $found->push($lead)
                : $found->concat(self::companyOwners($person));
        }

        return $found->unique('id')->values();
    }

    /** @return Collection<int, User> */
    public static function companyOwners(User $person): Collection
    {
        if ($person->company_id === null) {
            return new Collection;
        }

        return User::query()
            ->where('company_id', $person->company_id)
            ->where('role', Role::CompanyOwner)
            ->where('status', UserStatus::Active)
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u): bool => $u->isWorking())
            ->values();
    }
}
