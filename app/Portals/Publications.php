<?php

namespace App\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Models\ListingPin;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Состояние публикаций на порталах: старт, смена статуса, журнал, права. Сеть здесь не трогаем — это дело джобы. */
class Publications
{
    /** Через столько дней MyHome снимает объявление само. */
    private const MYHOME_TTL_DAYS = 30;

    public function __construct(private readonly Pins $pins, private readonly PortalAccounts $accounts = new PortalAccounts) {}

    /**
     * Ставит в очередь по одной записи на портал, всё или ничего.
     *
     * @param  list<Portal>  $portals
     * @return list<PortalPublication>
     *
     * @throws CrmForbidden пин закрыт или не ваш
     * @throws AlreadyPublished на одном из порталов уже есть живая публикация
     * @throws InvalidArgumentException черновик собран не для того, кто нажал (ошибка кода)
     * @throws PortalRejected у того, кто нажал, нет учётки на портале или вход на нём заведомо не пройдёт
     */
    public function start(ListingPin $pin, User $user, array $portals, ListingDraft $draft): array
    {
        if (! $pin->isActive() || ! $this->pins->canManage($pin, $user)) {
            throw new CrmForbidden('Cannot publish for this pin.');
        }

        // Черновик строят для того, кто нажал (DraftBuilder::build($listing, $user)): чужой номер — ошибка кода.
        if ($draft->contactPhone !== ($this->accounts->agentPhone($user) ?? '')) {
            throw new InvalidArgumentException('Draft contact phone is not the personal phone of the user who publishes.');
        }

        // Публикуем с учётки того, кто нажал (тимлид за агента — со своей). Все учётки — до первой строки: всё или ничего.
        $accounts = [];
        foreach ($portals as $portal) {
            $accounts[$portal->value] = $this->accountFor($user, $portal);
        }

        $payload = Secrets::scrub(get_object_vars($draft));

        try {
            return DB::transaction(function () use ($pin, $user, $portals, $draft, $payload, $accounts): array {
                $rows = [];
                foreach ($portals as $portal) {
                    $busy = PortalPublication::query()
                        ->where('listing_pin_id', $pin->id)
                        ->where('portal', $portal->value)
                        ->whereIn('status', $this->activeStatuses())
                        ->exists();
                    if ($busy) {
                        throw new AlreadyPublished("Already published or queued on {$portal->value}.");
                    }

                    $rows[] = $row = PortalPublication::query()->create([
                        'listing_pin_id' => $pin->id,
                        'user_id' => $user->id,
                        'portal_account_id' => $accounts[$portal->value]->id,
                        'portal' => $portal,
                        'status' => PublicationStatus::Queued,
                        'contact_name' => $draft->contactName,
                        'contact_phone' => $draft->contactPhone,
                        'payload' => $payload,
                    ]);
                    $this->journal(Journal::PORTAL_PUBLISH_REQUESTED, $row);
                }

                return $rows;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Гонка: параллельный запрос успел раньше проверки; индекс portal_publications_active — последняя защита.
            throw new AlreadyPublished('Already published or queued.', 0, $e);
        }
    }

    /** @throws PortalRejected */
    private function accountFor(User $user, Portal $portal): PortalAccount
    {
        $label = $portal === Portal::SsGe ? 'ss.ge' : 'MyHome';
        $account = $this->accounts->current($user, $portal);
        if ($account === null) {
            throw new PortalRejected(__('gshome.portals.start.no_account', ['portal' => $label]));
        }
        if ($account->status->blocksPublishing()) {
            $key = $account->status === PortalAccountStatus::PhoneNotApproved ? 'phone_not_approved' : 'auth_failed';

            throw new PortalRejected(__("gshome.portals.start.{$key}", ['portal' => $label]));
        }

        return $account;
    }

    /**
     * Повтор переиспользует ту же запись: из queued (первая попытка) и из failed (повтор).
     * Из unknown, publishing и published — нет: объявление уже есть или могло появиться.
     *
     * @throws AlreadyPublished запись в живом статусе или, пока она была failed, на портал поставили другую
     */
    public function markPublishing(PortalPublication $publication): void
    {
        if (! in_array($publication->status, [PublicationStatus::Queued, PublicationStatus::Failed], true)) {
            throw new AlreadyPublished("Cannot publish again from status {$publication->status->value}.");
        }

        $this->activate($publication, ['status' => PublicationStatus::Publishing, 'error' => null]);
    }

    public function markPublished(PortalPublication $publication, PublishedRef $ref): void
    {
        $this->activate($publication, [
            'status' => PublicationStatus::Published,
            'external_id' => $ref->externalId,
            'external_url' => $ref->url,
            'response' => Secrets::scrub($ref->response),
            'error' => null,
            'published_at' => now(),
            'expires_at' => $publication->portal === Portal::MyHome ? now()->addDays(self::MYHOME_TTL_DAYS) : null,
        ]);

        $this->journal(Journal::PORTAL_PUBLISHED, $publication, ['external_id' => $ref->externalId]);
    }

    /**
     * Ошибка — failed (можно повторить). Исход неизвестен (PortalOutcomeUnknown) — статус unknown, он держит место:
     * автоповтора нет, id объявления (если известен) сохраняем, человек проверит портал.
     */
    public function markFailed(PortalPublication $publication, Throwable|string $error): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;

        if ($error instanceof PortalOutcomeUnknown) {
            $attributes = ['status' => PublicationStatus::Unknown];
            if ($error->externalId !== null) {
                $attributes['external_id'] = $error->externalId;
            }
            $message = $error->externalId === null
                ? "Outcome unknown, check the portal: {$message}"
                : "Outcome unknown, check the portal (application {$error->externalId}): {$message}";
        } else {
            $attributes = ['status' => PublicationStatus::Failed];
        }

        $this->activate($publication, $attributes + ['error' => $message]);

        $this->journal(Journal::PORTAL_PUBLISH_FAILED, $publication, ['error' => $message]);
    }

    public function markRemoved(PortalPublication $publication): void
    {
        $publication->forceFill(['status' => PublicationStatus::Removed])->save();

        $this->journal(Journal::PORTAL_REMOVED, $publication);
    }

    /**
     * Сохранить смену статуса. Вход в живой статус может упереться в индекс portal_publications_active:
     * на этот портал уже поставили другую запись. Тогда — AlreadyPublished, модель возвращается к прежним значениям.
     * Своя транзакция (точка сохранения): ошибка индекса в Postgres иначе ломает внешнюю транзакцию.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AlreadyPublished
     */
    private function activate(PortalPublication $publication, array $attributes): void
    {
        try {
            DB::transaction(fn () => $publication->forceFill($attributes)->save());
        } catch (UniqueConstraintViolationException $e) {
            $publication->discardChanges();

            throw new AlreadyPublished("Already published or queued on {$publication->portal->value}.", 0, $e);
        }
    }

    /** @return list<string> */
    private function activeStatuses(): array
    {
        return array_values(array_map(
            fn (PublicationStatus $s): string => $s->value,
            array_filter(PublicationStatus::cases(), fn (PublicationStatus $s): bool => $s->isActive()),
        ));
    }

    /** @param  array<string, mixed>  $properties */
    private function journal(string $event, PortalPublication $publication, array $properties = []): void
    {
        Journal::record($event, $publication, [
            'portal' => $publication->portal->value,
            'listing_pin_id' => $publication->listing_pin_id,
        ] + $properties, $publication->user);
    }
}
