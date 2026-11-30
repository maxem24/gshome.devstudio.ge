<?php

namespace App\Portals;

/**
 * Объявление, прочитанное с портала (PortalClient::fetch), в полях ListingDraft.
 * Поле, которого на портале нет, в $fields отсутствует и не сравнивается.
 */
final readonly class PortalListing
{
    /**
     * @param  string  $status  состояние на портале: 'active' | 'moderation' | 'removed' | 'draft'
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
}
