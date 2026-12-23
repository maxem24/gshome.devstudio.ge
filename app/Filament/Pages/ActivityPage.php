<?php

namespace App\Filament\Pages;

use App\Access\OrgAccess;
use App\Models\PageVisit;
use App\Models\User;
use App\Models\UserSession;
use App\Presence\Presence;
use App\Presence\PresenceStatus;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Активность сотрудников (решение 15.12.2026, docs/GSHome/20_Активность.md): кто в сети, где он
 * в системе, сколько работал сегодня; по человеку — его день: сессии и страницы. Руководителям.
 */
class ActivityPage extends Page implements HasTable
{
    use InteractsWithTable;

    public const TIMEZONE = 'Asia/Tbilisi';

    protected string $view = 'filament.pages.activity';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?string $slug = 'activity';

    protected static ?int $navigationSort = 7;

    /** Чей день открыт под таблицей. */
    #[Url]
    public ?int $person = null;

    /** Какой день, Y-m-d по Тбилиси. */
    #[Url]
    public ?string $day = null;

    public static function canAccess(): bool
    {
        return OrgAccess::canSeeTeamReports(Auth::user());
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.crm.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('gshome.activity.title');
    }

    public function getTitle(): string
    {
        return __('gshome.activity.title');
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    public function table(Table $table): Table
    {
        $presence = app(Presence::class);
        // Статус считается один раз на человека за отрисовку: колонки читают его по нескольку раз.
        $memo = [];
        $now = function (User $u) use ($presence, &$memo): array {
            return $memo[$u->id] ??= $presence->now($u);
        };

        return $table
            ->query(fn (): Builder => OrgAccess::visibleUsers($this->viewer())->orderBy('name'))
            ->columns([
                TextColumn::make('name')->label(__('gshome.activity.person')),
                TextColumn::make('status')->label(__('gshome.activity.status_label'))->badge()
                    ->state(fn (User $u): PresenceStatus => $now($u)['status']),
                TextColumn::make('where')->label(__('gshome.activity.where'))->wrap()->placeholder('—')
                    // Без ссылки: нажатие на любую колонку открывает день человека здесь же (19.12.2026).
                    ->state(fn (User $u): ?string => $now($u)['label']),
                TextColumn::make('since')->label(__('gshome.activity.since'))->placeholder('—')
                    ->state(fn (User $u): ?string => self::local($now($u)['since'])?->format('H:i')),
                TextColumn::make('today')->label(__('gshome.activity.today'))
                    ->state(fn (User $u): string => self::duration(self::activeSeconds($u, self::today()))),
                TextColumn::make('last_seen')->label(__('gshome.activity.last_seen'))->placeholder('—')
                    ->state(fn (User $u): ?string => $now($u)['status'] === PresenceStatus::Offline
                        ? self::local($now($u)['last_seen'])?->format('d.m.Y H:i')
                        : null),
            ])
            ->recordAction('openDay')
            ->recordUrl(null)
            ->paginated(false);
    }

    /** Нажатие на строку — день человека под таблицей. */
    public function openDay(int|string $record): void
    {
        $id = (int) $record;
        abort_unless(OrgAccess::visibleUsers($this->viewer())->whereKey($id)->exists(), 403);
        $this->person = $id;
        $this->day ??= self::today()->toDateString();
    }

    public function shiftDay(int $days): void
    {
        $this->day = self::clampDay($this->selectedDay()->addDays($days))->toDateString();
    }

    /** Дата из календаря: пустая или вне хранимого месяца — ближайшая допустимая. */
    public function updatedDay(): void
    {
        $this->day = $this->selectedDay()->toDateString();
    }

    /** Выбранный день по Тбилиси; значение приходит из адреса и календаря, поэтому проверяется здесь. */
    public function selectedDay(): Carbon
    {
        if ($this->day === null || ! Carbon::hasFormat($this->day, 'Y-m-d')) {
            return self::today();
        }

        return self::clampDay(Carbon::parse($this->day, self::TIMEZONE)->startOfDay());
    }

    public static function firstDay(): Carbon
    {
        return self::today()->subDays(Presence::KEEP_DAYS);
    }

    private static function clampDay(Carbon $day): Carbon
    {
        return $day->max(self::firstDay())->min(self::today());
    }

    /**
     * День выбранного человека: сессии (вход, выход, как закончилась) и страницы с длительностью.
     *
     * @return array{name: string, day: string, active: string, sessions: list<array{from: string, to: string, end: ?string, visits: list<array{at: string, label: string, path: string, active: string, idle: bool}>}>}|null
     */
    public function dayView(): ?array
    {
        if ($this->person === null) {
            return null;
        }
        $user = OrgAccess::visibleUsers($this->viewer())->whereKey($this->person)->first();
        if (! $user instanceof User) {
            return null;
        }
        $start = $this->selectedDay();
        $end = $start->copy()->addDay();

        $sessions = UserSession::query()
            ->where('user_id', $user->id)
            ->where('started_at', '<', $end->toIso8601String())
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start->toIso8601String()))
            ->with(['visits' => fn ($q) => $q->orderBy('started_at')])
            ->orderBy('started_at')
            ->get();

        return [
            'name' => $user->name,
            'day' => $start->format('d.m.Y'),
            'active' => self::duration(self::activeSeconds($user, $start)),
            'sessions' => $sessions->map(fn (UserSession $s): array => [
                'from' => self::local($s->started_at)?->format('H:i') ?? '',
                'to' => self::local($s->ended_at ?? $s->last_seen_at)?->format('H:i') ?? '',
                'end' => $s->ended_at === null ? null : __('gshome.activity.end.'.($s->end_reason ?? 'timeout')),
                'visits' => $s->visits->map(fn (PageVisit $v): array => [
                    'at' => self::local($v->started_at)?->format('H:i') ?? '',
                    'label' => $v->label,
                    'path' => $v->path,
                    'active' => self::duration($v->active_seconds),
                    'idle' => $v->active_seconds === 0,
                ])->all(),
            ])->all(),
        ];
    }

    public static function today(): Carbon
    {
        return Carbon::now(self::TIMEZONE)->startOfDay();
    }

    /** Активные секунды страниц, начатых в этот день по Тбилиси. */
    private static function activeSeconds(User $user, CarbonInterface $dayStart): int
    {
        return (int) PageVisit::query()
            ->where('user_id', $user->id)
            ->where('started_at', '>=', $dayStart->toIso8601String())
            ->where('started_at', '<', $dayStart->copy()->addDay()->toIso8601String())
            ->sum('active_seconds');
    }

    private static function local(?CarbonInterface $at): ?CarbonInterface
    {
        return $at?->copy()->setTimezone(self::TIMEZONE);
    }

    private static function duration(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return $h > 0 ? __('gshome.activity.hm', ['h' => $h, 'm' => $m]) : __('gshome.activity.m', ['m' => $m]);
    }
}
