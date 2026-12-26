<?php

namespace App\RealEstate;

use Illuminate\Support\Carbon;

/** Состояние запроса номера (ответ POST /listings/{id}/phone и GET /listing-phones/{id}). */
final readonly class ListingPhoneRequest
{
    /** @param  array<string, mixed>|null  $listing */
    public function __construct(
        public string $id,
        public string $status,
        public int $etaSeconds,
        public int $pollAfterMs,
        public ?Carbon $deadlineAt,
        public ?string $error,
        public ?array $listing,
    ) {}

    public function finished(): bool
    {
        return in_array($this->status, ['done', 'failed', 'stale'], true);
    }

    public static function fromApi(mixed $data): self
    {
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['status'] ?? null)) {
            throw new \UnexpectedValueException('нет id или status запроса номера');
        }
        $deadline = $data['deadline_at'] ?? null;
        $listing = $data['listing'] ?? null;
        $error = $data['error'] ?? null;

        return new self(
            $data['id'],
            $data['status'],
            max(0, (int) ($data['eta_seconds'] ?? 0)),
            max(1000, (int) ($data['poll_after_ms'] ?? 2000)),
            is_string($deadline) && $deadline !== '' ? Carbon::parse($deadline) : null,
            is_string($error) && $error !== '' ? $error : null,
            is_array($listing) ? $listing : null,
        );
    }
}
