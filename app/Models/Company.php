<?php

namespace App\Models;

use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * @property ?string $google_spreadsheet_id таблица компании для строк после публикации (пусто — запись выключена)
 * @property ?string $google_sheet_name
 */
#[Fillable(['name', 'archived_at', 'google_spreadsheet_id', 'google_sheet_name'])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'telegram_chat_id' => 'integer',
        ];
    }

    /** @return Attribute<string, string> */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (string $value): string => $value,
            set: fn (string $value): string => Str::squish($value),
        );
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Phone, $this> */
    public function phones(): HasMany
    {
        return $this->hasMany(Phone::class);
    }

    /** @return MorphMany<Activity, $this> записи журнала про компанию */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Общий чат привязан и компания работает: в архивную группа ничего не получает. */
    public function canReceiveTelegram(): bool
    {
        return $this->telegram_chat_id !== null && ! $this->isArchived();
    }

    /** @param Builder<Company> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }
}
