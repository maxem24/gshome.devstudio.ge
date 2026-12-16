<?php

namespace App\Crm;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Exceptions\DealClosed;
use App\Enums\DealStatus;
use App\Enums\Direction;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Client;
use App\Models\Deal;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Сделки: открыть, двигать по этапам, закрыть. Закрытую сделку менять нельзя. */
class Deals
{
    public function __construct(private readonly Pins $pins) {}

    public function open(ListingPin $pin, Client $client, User $by): Deal
    {
        if (! $pin->isActive() || ! $this->pins->canManage($pin, $by)) {
            throw new CrmForbidden('Cannot open a deal on this pin.');
        }

        try {
            return DB::transaction(function () use ($pin, $client, $by): Deal {
                // Порядок блокировок един: объект, затем сделка, затем пин.
                app(ListingObjects::class)->lockOfPin($pin);
                $this->lockActivePin($pin, $by);
                if ($pin->deals()->where('client_id', $client->id)->exists()) {
                    throw new CrmForbidden('This client already has a deal on this pin.');
                }

                $stage = DealStages::first()->key;
                $deal = Deal::query()->create([
                    'listing_pin_id' => $pin->id,
                    'client_id' => $client->id,
                    'user_id' => $pin->user_id,
                    'stage' => $stage,
                    'status' => DealStatus::Open,
                ]);
                $this->logStage($deal, null, $stage, $by);
                Journal::record(Journal::DEAL_OPENED, $deal, $this->props($deal) + ['stage' => $stage], $by);
                $this->pins->touch($pin);

                return $deal;
            });
        } catch (UniqueConstraintViolationException) {
            throw new CrmForbidden('This client already has a deal on this pin.');
        }
    }

    public function moveStage(Deal $deal, string $key, User $by): void
    {
        $stage = DealStages::find($key);
        if ($stage === null || $stage->hidden || $stage->kind !== 'normal') {
            throw new CrmForbidden('Stage is not available.');
        }

        DB::transaction(function () use ($deal, $key, $by): void {
            $this->lockOpen($deal, $by);
            $from = $deal->stage;
            $deal->update(['stage' => $key]);
            $this->logStage($deal, $from, $key, $by);
            Journal::record(Journal::DEAL_STAGE_CHANGED, $deal, $this->props($deal) + ['from' => $from, 'to' => $key], $by);
            $this->pins->touch($deal->pin);
        });
    }

    public function win(Deal $deal, string $amount, string $currency, User $by, ?string $partnerShare = null, ?Lease $lease = null): void
    {
        // Аренда без срока договора не закрывается, продажа со сроком тоже: направление не меняется, читаем сразу.
        if (($deal->pin->direction === Direction::Rent) !== ($lease !== null)) {
            throw new CrmForbidden('Lease is required for rent and forbidden for sale.');
        }
        if (! DealIntake::isMoney($amount)) {
            throw new CrmForbidden('Amount must be a positive number.');
        }
        if (! in_array($currency, config('crm.currencies'), true)) {
            throw new CrmForbidden('Unknown currency.');
        }
        $amount = DealIntake::money($amount);
        $stage = $this->terminalStage('won');
        $partnerShare = $partnerShare === null ? null : trim($partnerShare);
        $partnerShare = $partnerShare === '' ? null : $partnerShare;
        if ($partnerShare !== null) {
            if (! DealIntake::isMoney($partnerShare) || bccomp($partnerShare, $amount, 2) >= 0) {
                throw new CrmForbidden('Partner share must be positive and less than the amount.');
            }
            $partnerShare = DealIntake::money($partnerShare);
        }

        // Сначала склейка дублей, без блокировки: запрос карточки не должен её держать.
        // Потом объект: второй win на той же квартире дождётся его и увидит «закрыт».
        app(ListingObjects::class)->unite($deal->pin);
        DB::transaction(function () use ($deal, $amount, $currency, $stage, $partnerShare, $lease, $by): void {
            app(ListingObjects::class)->lockOfPin($deal->pin);
            $this->lockOpen($deal, $by);
            // Партнёр читается из строки под блокировкой: его могли снять или назначить за это время.
            if (($deal->partner_user_id === null) !== ($partnerShare === null)) {
                throw new CrmForbidden('Partner share is required with a partner and forbidden without one.');
            }
            $from = $deal->stage;
            $deal->update([
                'stage' => $stage,
                'status' => DealStatus::Won,
                'amount' => $amount,
                'currency' => $currency,
                'partner_share' => $partnerShare,
                'closed_at' => now(),
                'lease_starts_on' => $lease?->startsOn,
                'lease_ends_on' => $lease?->endsOn,
            ]);
            $this->logStage($deal, $from, $stage, $by);
            Journal::record(Journal::DEAL_WON, $deal, $this->props($deal) + ['amount' => $amount, 'currency' => $currency, 'partner_share' => $partnerShare, 'lease_starts_on' => $lease?->startsOn->toDateString(), 'lease_ends_on' => $lease?->endsOn->toDateString()], $by);
            $this->pins->touch($deal->pin);
            // Свой пин закрывается «won», объект — для всех остальных (их открытые сделки станут «недоступен»).
            $this->pins->win($deal->pin, $deal, $by);
            app(Exclusives::class)->startProbation($deal, $by);
        });
    }

    /** Срок договора выигранной аренды: ввести или поправить; журнал «было → стало». */
    public function updateLease(Deal $deal, Lease $lease, User $by): void
    {
        DB::transaction(function () use ($deal, $lease, $by): void {
            // Порядок блокировок тот же: объект, затем сделка. Закрытая сделка lockOpen не проходит, поэтому строку берём сами.
            // Объект выигранной сделки уже закрыт, поэтому ListingObjects::lock (он такой отвергает) не годится: берём строку как есть.
            $pinId = Deal::query()->whereKey($deal->getKey())->value('listing_pin_id');
            $objectId = ListingPin::query()->whereKey($pinId)->value('object_id');
            ListingObject::query()->whereKey($objectId)->lockForUpdate()->first();
            $fresh = Deal::query()->whereKey($deal->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->canManage($fresh, $by) || $fresh->status !== DealStatus::Won || $fresh->pin->direction !== Direction::Rent) {
                throw new CrmForbidden('Cannot change the lease of this deal.');
            }

            $from = [$fresh->lease_starts_on?->toDateString(), $fresh->lease_ends_on?->toDateString()];
            $to = [$lease->startsOn->toDateString(), $lease->endsOn->toDateString()];
            if ($from === $to) {
                return;
            }
            // Дата напоминания считалась от прежнего конца: новый срок получит свою.
            $fresh->update(['lease_starts_on' => $lease->startsOn, 'lease_ends_on' => $lease->endsOn, 'lease_notice_for' => null]);
            app(Exclusives::class)->moveProbation($fresh);
            Journal::record(Journal::DEAL_LEASE_CHANGED, $fresh, $this->props($fresh) + ['from' => $from, 'to' => $to], $by);
            $deal->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Кому сообщить о конце аренды: агент и партнёр (если работают), тимлид каждого; у кого тимлида нет
     * или он не работает — владельцы его компании. Без повторов.
     *
     * @return Collection<int, User>
     */
    public function leaseRecipients(Deal $deal): Collection
    {
        $people = collect([$deal->agent, $deal->partner])->filter();
        $found = collect();
        foreach ($people as $person) {
            if ($person->isWorking()) {
                $found->push($person);
            }
            $lead = $person->team_lead_id === null ? null : $person->teamLead;
            if ($lead !== null && $lead->isWorking()) {
                $found->push($lead);
            } else {
                $found = $found->concat($this->companyOwners($person));
            }
        }

        return $found->unique('id')->values();
    }

    /**
     * Исполнитель системной задачи по аренде: агент, а если не работает — его тимлид, затем владелец компании.
     */
    public function leaseAssignee(Deal $deal): ?User
    {
        $agent = $deal->agent;
        if ($agent === null) {
            return null;
        }
        if ($agent->isWorking()) {
            return $agent;
        }
        $lead = $agent->team_lead_id === null ? null : $agent->teamLead;
        if ($lead !== null && $lead->isWorking()) {
            return $lead;
        }

        return $this->companyOwners($agent)->first();
    }

    /** @return Collection<int, User> */
    private function companyOwners(User $person): Collection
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
            ->filter(fn (User $u): bool => $u->isWorking());
    }

    /**
     * Открытые сделки этого клиента на других пинах того же объекта: «клиент уже у коллеги».
     *
     * @return Collection<int, Deal>
     */
    public function othersOnObject(ListingPin $pin, Client $client): Collection
    {
        return Deal::query()
            ->where('client_id', $client->id)
            ->where('status', DealStatus::Open)
            ->whereHas('pin', fn ($q) => $q->where('object_id', $pin->object_id)->whereKeyNot($pin->id))
            ->with('agent')
            ->orderBy('id')
            ->get();
    }

    public function lose(Deal $deal, string $reason, User $by): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CrmForbidden('Reason is required.');
        }
        $stage = $this->terminalStage('lost');

        DB::transaction(function () use ($deal, $reason, $stage, $by): void {
            $this->lockOpen($deal, $by);
            $from = $deal->stage;
            $deal->update([
                'stage' => $stage,
                'status' => DealStatus::Lost,
                'lost_reason' => $reason,
                'closed_at' => now(),
            ]);
            $this->logStage($deal, $from, $stage, $by);
            Journal::record(Journal::DEAL_LOST, $deal, $this->props($deal), $by);
            $this->pins->touch($deal->pin);
        });
    }

    /**
     * Анкета клиента и цена: оба необязательны, но цена и валюта — парой.
     *
     * @param  array<string, mixed>  $intake
     */
    public function updateIntake(Deal $deal, array $intake, ?string $price, ?string $priceCurrency, User $by): void
    {
        $price = $price === null ? null : trim($price);
        $priceCurrency = $priceCurrency === null ? null : trim($priceCurrency);
        $price = $price === '' ? null : $price;
        $priceCurrency = $priceCurrency === '' ? null : $priceCurrency;
        if (($price === null) !== ($priceCurrency === null)) {
            throw new CrmForbidden('Price and currency go together.');
        }
        if ($price !== null) {
            if (! DealIntake::isMoney($price)) {
                throw new CrmForbidden('Price must be a positive number.');
            }
            if (! in_array($priceCurrency, config('crm.currencies'), true)) {
                throw new CrmForbidden('Unknown currency.');
            }
            $price = DealIntake::money($price);
        }

        DB::transaction(function () use ($deal, $intake, $price, $priceCurrency, $by): void {
            $this->lockOpen($deal, $by);
            $new = DealIntake::clean($deal->pin->direction, $intake);
            /** @var array<string, mixed> $old */
            $old = $deal->intake ?? [];

            $changed = [];
            foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
                if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                    $changed[$key] = ['from' => $old[$key] ?? null, 'to' => $new[$key] ?? null];
                }
            }
            if ($deal->price !== $price) {
                $changed['price'] = ['from' => $deal->price, 'to' => $price];
            }
            if ($deal->price_currency !== $priceCurrency) {
                $changed['price_currency'] = ['from' => $deal->price_currency, 'to' => $priceCurrency];
            }
            if ($changed === []) {
                return;
            }

            $deal->update(['intake' => $new, 'price' => $price, 'price_currency' => $priceCurrency]);
            Journal::record(Journal::DEAL_INTAKE_CHANGED, $deal, $this->props($deal) + ['changed' => $changed], $by);
            $this->pins->touch($deal->pin);
        });
    }

    /** Партнёр по сделке: зарегистрированный агент круга компаний агента сделки; null снимает. */
    public function setPartner(Deal $deal, ?User $partner, User $by): void
    {
        DB::transaction(function () use ($deal, $partner, $by): void {
            $this->lockOpen($deal, $by);
            $previous = $deal->partner_user_id;
            if ($previous === $partner?->id) {
                return;
            }

            if ($partner === null) {
                $this->removePartner($deal, 'manual', $by);

                return;
            }
            if (! OrgAccess::canPartner($deal->agent, $partner)) {
                throw new CrmForbidden('This user cannot be a partner.');
            }

            $deal->update(['partner_user_id' => $partner->id]);
            Journal::record(Journal::DEAL_PARTNER_SET, $deal, $this->props($deal) + ['partner_id' => $partner->id, 'previous_id' => $previous], $by);
            $this->pins->touch($deal->pin);
        });
    }

    /**
     * Снять партнёра; причина: manual | became_holder.
     *
     * @internal Без блокировки и проверки прав: вызывающий обязан держать блокировку строки сделки
     *           внутри транзакции (только слушатель и setPartner).
     */
    public function removePartner(Deal $deal, string $reason, User $by): void
    {
        $previous = $deal->partner_user_id;
        if ($previous === null) {
            return;
        }

        $deal->update(['partner_user_id' => null]);
        Journal::record(Journal::DEAL_PARTNER_REMOVED, $deal, $this->props($deal) + ['partner_id' => $previous, 'reason' => $reason], $by);
        $this->pins->touch($deal->pin);
    }

    public function isPartner(Deal $deal, User $user): bool
    {
        return $deal->partner_user_id !== null && $deal->partner_user_id === $user->id;
    }

    /** Агент сделки либо тот, кто его видит по ступени (как с закреплениями — и для ушедшего агента). */
    public function canManage(Deal $deal, User $user): bool
    {
        return $deal->user_id === $user->id || OrgAccess::canSee($user, $deal->agent);
    }

    /** Ключ видимого этапа нужного вида. */
    private function terminalStage(string $kind): string
    {
        foreach (DealStages::visible() as $stage) {
            if ($stage->kind === $kind) {
                return $stage->key;
            }
        }

        throw new CrmForbidden("No visible stage of kind {$kind}.");
    }

    /**
     * Перечитать сделку под блокировкой: за это время её могли закрыть закрытием пина.
     * Порядок блокировок общий: объект, затем сделка, затем пин. Объект берём первым, иначе закрытие
     * объекта (объект, пины, их сделки) пересечётся с этим вызовом (сделка, пин) и даст взаимоблокировку.
     */
    public function lockOpen(Deal $deal, User $by): void
    {
        $pinId = Deal::query()->whereKey($deal->getKey())->value('listing_pin_id');
        app(ListingObjects::class)->lockOfPin(ListingPin::query()->findOrFail($pinId));

        $fresh = Deal::query()->whereKey($deal->getKey())->lockForUpdate()->firstOrFail();
        if (! $this->canManage($fresh, $by)) {
            throw new CrmForbidden('Cannot change this deal.'); // чужому о состоянии сделки не говорим
        }
        if (! $fresh->isOpen()) {
            throw new DealClosed('Deal is closed.');
        }
        if (! $fresh->pin->isActive()) {
            throw new CrmForbidden('Cannot change this deal.');
        }
        $deal->setRawAttributes($fresh->getAttributes(), true);
        $deal->unsetRelations(); // агент, партнёр и пин могли смениться при передаче пина
    }

    /** Права проверялись по модели до блокировки: пин мог закрыться или сменить держателя. */
    private function lockActivePin(ListingPin $pin, User $by): void
    {
        $fresh = ListingPin::query()->whereKey($pin->getKey())->lockForUpdate()->firstOrFail();
        if (! $fresh->isActive() || $fresh->user_id !== $pin->user_id || ! $this->pins->canManage($fresh, $by)) {
            throw new CrmForbidden('Pin changed, reload it.');
        }
        $pin->setRawAttributes($fresh->getAttributes(), true);
    }

    private function logStage(Deal $deal, ?string $from, string $to, User $by): void
    {
        $deal->stageChanges()->create(['from_stage' => $from, 'to_stage' => $to, 'changed_by' => $by->id, 'changed_at' => now()]);
    }

    /** @return array<string, int> */
    private function props(Deal $deal): array
    {
        return ['deal_id' => $deal->id, 'client_id' => $deal->client_id, 'listing_id' => $deal->pin->listing_id];
    }
}
