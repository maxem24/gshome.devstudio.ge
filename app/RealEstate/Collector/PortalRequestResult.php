<?php

namespace App\RealEstate\Collector;

/** Запись portal-requests: статус, код ошибки и результат сборщика (только в финальных статусах). */
final readonly class PortalRequestResult
{
    public const FINAL = ['done', 'failed', 'unknown', 'expired'];

    /** @param  ?array<mixed>  $result */
    public function __construct(
        public string $id,
        public string $status,
        public ?string $errorCode,
        public ?array $result,
        public ?string $deadlineAt,
    ) {}

    /** @param  array<mixed>  $json */
    public static function fromJson(array $json): self
    {
        return new self(
            (string) ($json['id'] ?? ''),
            (string) ($json['status'] ?? ''),
            is_string($json['error_code'] ?? null) ? $json['error_code'] : null,
            is_array($json['result'] ?? null) ? $json['result'] : null,
            is_string($json['deadline_at'] ?? null) ? $json['deadline_at'] : null,
        );
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }
}
