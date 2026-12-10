<?php

namespace App\Jobs;

use App\Crm\Journal;
use App\Models\PortalPublication;
use App\Portals\PublicationStatus;
use App\Sheets\ListingSheet;
use App\Sheets\PublicationSheetRow;
use App\Sheets\SheetWriteFailed;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Строка опубликованного объявления в Google-таблицу компании (спека 2026-12-09-google-sheets).
 * Одна попытка, без автоповтора (решение 09.12): append не идемпотентен, потерянный ответ при повторе дал бы
 * дубль. Неудача — пометка на публикации и ручная кнопка «Записать в таблицу». Публикацию не трогает.
 */
class WriteListingSheetRow implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Худший случай ListingSheet::append (~42 с) + замок публикации (5 с) < 55 < TTL замка (80) < retry_after (90). */
    public int $timeout = 55;

    public function __construct(public readonly int $publicationId) {}

    public function handle(ListingSheet $sheet): void
    {
        // Автозапись и ручная кнопка одновременно: вторая ждёт и видит sheet_row_at.
        $lock = Cache::lock('sheets:publication:'.$this->publicationId, 80);
        try {
            $lock->block(5, fn () => $this->write($sheet));
        } catch (LockTimeoutException) {
            // Первая ещё пишет — её итог и будет на карточке.
        }
    }

    private function write(ListingSheet $sheet): void
    {
        $row = PortalPublication::query()->with(['pin', 'user.company'])->find($this->publicationId);
        if ($row === null || $row->status !== PublicationStatus::Published || $row->sheet_row_at !== null) {
            return;
        }
        // Компания того, чья учётка отправила объявление. Чужую таблицу не пишем.
        $company = $row->user?->company;
        if ($company === null || ! $sheet->enabledFor($company)) {
            return;
        }

        try {
            $sheet->append($company, PublicationSheetRow::of($row));
        } catch (SheetWriteFailed $e) {
            $this->markFailed($row, $e->status);

            return;
        }
        $row->forceFill(['sheet_row_at' => now(), 'sheet_error' => null])->save();
        Journal::record(Journal::PORTAL_SHEET_WRITTEN, $row, ['portal' => $row->portal->value, 'company_id' => $company->id], $row->user);
    }

    /**
     * Воркер убит по таймауту или упало что-то кроме ответа Google: без этого карточка не показала бы
     * ни «не записалось», ни кнопку повтора.
     */
    public function failed(Throwable $e): void
    {
        $row = PortalPublication::query()->with('user')->find($this->publicationId);
        if ($row !== null && $row->sheet_row_at === null) {
            $this->markFailed($row, null);
        }
    }

    private function markFailed(PortalPublication $row, ?int $status): void
    {
        $row->forceFill(['sheet_error' => 'failed'])->save();
        Journal::record(Journal::PORTAL_SHEET_FAILED, $row, ['portal' => $row->portal->value, 'status' => $status], $row->user);
    }
}
