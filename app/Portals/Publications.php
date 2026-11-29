<?php

namespace App\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Models\ListingPin;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Состояние публикаций на порталах: старт, смена статуса, журнал, права. Сеть здесь не трогаем — это дело джобы. */
class Publications
{
    /** Через столько дней MyHome снимает объявление само. */
    private const MYHOME_TTL_DAYS = 30;

    public function __construct(private readonly Pins $pins) {}

    /**
     * Ставит в очередь по одной записи на портал, всё или ничего.
     *
     * @param  list<Portal>  $portals
     * @return list<PortalPublication>
     *
     * @throws CrmForbidden пин закрыт или не ваш
     * @throws AlreadyPublished на одном из порталов уже есть живая публикация
     */
    public function start(ListingPin $pin, User $user, array $portals, ListingDraft $draft): array
    {
        if (! $pin->isActive() || ! $this->pins->canManage($pin, $user)) {
            throw new CrmForbidden('Cannot publish for this pin.');
        }

        $payload = Secrets::scrub(get_object_vars($draft));

        try {
            return DB::transaction(function () use ($pin, $user, $portals, $draft, $payload): array {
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

    public function markPublishing(PortalPublication $publication): void
    {
        $publication->forceFill(['status' => PublicationStatus::Publishing, 'error' => null])->save();
    }

    public function markPublished(PortalPublication $publication, PublishedRef $ref): void
    {
        $publication->forceFill([
            'status' => PublicationStatus::Published,
            'external_id' => $ref->externalId,
            'external_url' => $ref->url,
            'response' => Secrets::scrub($ref->response),
            'error' => null,
            'published_at' => now(),
            'expires_at' => $publication->portal === Portal::MyHome ? now()->addDays(self::MYHOME_TTL_DAYS) : null,
        ])->save();

        $this->journal(Journal::PORTAL_PUBLISHED, $publication, ['external_id' => $ref->externalId]);
    }

    /** Исход неизвестен (PortalOutcomeUnknown) — id заявки сохраняем: человек проверит портал. */
    public function markFailed(PortalPublication $publication, Throwable|string $error): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;
        $attributes = ['status' => PublicationStatus::Failed];

        if ($error instanceof PortalOutcomeUnknown) {
            $attributes['external_id'] = $error->externalId;
            $message = $error->externalId === null
                ? "Outcome unknown, check the portal: {$message}"
                : "Outcome unknown, check the portal (application {$error->externalId}): {$message}";
        }

        $publication->forceFill($attributes + ['error' => $message])->save();

        $this->journal(Journal::PORTAL_PUBLISH_FAILED, $publication, ['error' => $message]);
    }

    public function markRemoved(PortalPublication $publication): void
    {
        $publication->forceFill(['status' => PublicationStatus::Removed])->save();

        $this->journal(Journal::PORTAL_REMOVED, $publication);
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
