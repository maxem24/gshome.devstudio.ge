<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Retention\RetentionMode;
use App\Retention\RetentionRecipients;
use App\Retention\RetentionReport;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/** «Проверка»: вопросы о сроках хранения; владельцу группы — ещё отчёт «что было бы удалено». */
class RetentionPage extends Page
{
    protected string $view = 'filament.pages.retention';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $slug = 'retention';

    protected static ?int $navigationSort = 4;

    #[Url]
    public string $tab = 'questions';

    /** Агентам страница нужна, только когда вопросы включены или ещё висят. */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ($user->role === Role::Owner
            || RetentionMode::current() === RetentionMode::ASK
            || self::waiting($user)->exists());
    }

    public static function getNavigationBadge(): ?string
    {
        $user = Auth::user();
        $count = $user instanceof User ? self::waiting($user)->count() : 0;

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.crm.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('retention.title');
    }

    public function getTitle(): string
    {
        return __('retention.title');
    }

    /** Ответили — список строится заново. */
    #[On('retention-answered')]
    public function answered(): void {}

    public function seesReport(): bool
    {
        return $this->viewer()->role === Role::Owner;
    }

    /** @return list<array{id: int, type: string, record: int, title: string, url: string, people: string, by: string, late: bool}> */
    public function questions(): array
    {
        $rows = [];
        foreach (self::waiting($this->viewer())->orderBy('answer_by')->orderBy('id')->get() as $check) {
            $record = $check->record();
            if ($record === null) {
                continue;
            }
            $pin = $record instanceof ListingPin ? $record : null;
            $rows[] = [
                'id' => $check->id,
                'type' => $check->subject_type,
                'record' => $check->subject_id,
                'title' => $pin === null
                    ? trim($record->first_name.' '.$record->last_name)
                    : ($pin->object->title ?? '№'.$pin->listing_id),
                'url' => $pin === null
                    ? ClientResource::getUrl('view', ['record' => $record])
                    : ListingView::getUrl(['listing' => $pin->listing_id]),
                'people' => RetentionRecipients::responsible($record)->pluck('name')->implode(', '),
                'by' => $check->answer_by->copy()->timezone(config('crm.timezone'))->format('d.m.Y'),
                'late' => $check->status === RetentionCheck::EXPIRED,
            ];
        }

        return $rows;
    }

    /** @return array{mode: string, asked: int, groups: array<string, list<array<string, mixed>>>, closed: array{pins: int, objects: int, clients: int}}|null */
    public function report(): ?array
    {
        if (! $this->seesReport() || $this->tab !== 'report') {
            return null;
        }
        $report = app(RetentionReport::class);
        $groups = array_fill_keys(RetentionReport::GROUPS, []);
        foreach ($report->rows() as $row) {
            $groups[$row['group']][] = $row + [
                'url' => $row['type'] === RetentionCheck::PIN
                    ? ListingView::getUrl(['listing' => (int) $row['listing_id']])
                    : ClientResource::getUrl('view', ['record' => $row['id']]),
            ];
        }

        // Пока сайт не ответил, вопрос не задаём.
        $asked = array_sum(array_map(count(...), $groups)) - count($groups['unknown']);

        return ['mode' => RetentionMode::current(), 'asked' => $asked, 'groups' => $groups, 'closed' => $report->closed()];
    }

    /**
     * Ответ «сдан» или «нашёл» дан — из списка вопрос уходит; передумать можно в карточке.
     *
     * @return Builder<RetentionCheck>
     */
    private static function waiting(User $user): Builder
    {
        return RetentionRecipients::askedOf(RetentionCheck::query()->unanswered(), $user);
    }

    private function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
