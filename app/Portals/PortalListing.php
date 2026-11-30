<?php

namespace App\Portals;

/**
 * Объявление, прочитанное с портала (PortalClient::fetch), в полях ListingDraft.
 * Поле, которого на портале нет, в $fields отсутствует и не сравнивается.
 */
final readonly class PortalListing
{
    /**
     * @param  string  $status  состояние на портале: 'active' | 'moderation' | 'unpaid' | 'removed' | 'draft'
     * @param  array<string, mixed>  $fields  ключи — имена свойств ListingDraft из PortalDiff::COMPARED
     * @param  int  $photoCount  число фото на портале (только сравнение)
     * @param  ?string  $number  номер объявления на портале
     * @param  ?string  $url  ссылка на объявление
     */
    public function __construct(
        public string $status,
        public array $fields,
        public int $photoCount,
        public ?string $number,
        public ?string $url,
    ) {}

    /** @return array{status: string, fields: array<string, mixed>, photoCount: int, number: ?string, url: ?string} для portal_state */
    public function toArray(): array
    {
        return ['status' => $this->status, 'fields' => $this->fields, 'photoCount' => $this->photoCount, 'number' => $this->number, 'url' => $this->url];
    }

    /** @param  array<string, mixed>  $data  portal_state, записанный toArray() */
    public static function fromArray(array $data): self
    {
        return new self(
            is_string($data['status'] ?? null) ? $data['status'] : 'active',
            is_array($data['fields'] ?? null) ? $data['fields'] : [],
            is_numeric($data['photoCount'] ?? null) ? (int) $data['photoCount'] : 0,
            is_scalar($data['number'] ?? null) ? (string) $data['number'] : null,
            is_string($data['url'] ?? null) ? $data['url'] : null,
        );
    }
}
