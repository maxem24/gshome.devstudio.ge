<?php

namespace App\Filament\Pages;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Crm\Register;
use App\Enums\CommissionKind;
use App\Enums\Direction;
use App\Enums\Role;
use App\Models\ListingPin;
use App\Models\User;
use App\Portals\Portal;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Реестр объектов в работе (спека 2026-12-15-agreements-register) — замена Excel-файла агентства.
 * Агент видит свои участия; руководитель — участия своих людей, сгруппированные по объекту.
 */
class RegisterPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.register';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static ?string $slug = 'register';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.crm.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('gshome.register.title');
    }

    public function getTitle(): string
    {
        return __('gshome.register.title');
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    /** Вложенность «объект → агенты» нужна руководителям; агент видит только свои строки. */
    private function isLead(): bool
    {
        return $this->viewer()->role !== Role::Agent;
    }

    public function table(Table $table): Table
    {
        $viewer = $this->viewer();
        $lead = $this->isLead();

        return $table
            // Группа Filament склеивает только соседние строки: у руководителя сначала объект (свежее взятие — выше).
            ->query(fn (): Builder => Register::query($viewer, $this->registerFilters())
                ->when($lead, fn (Builder $q): Builder => Register::groupOrder($q, $viewer))
                ->orderByDesc('listing_pins.created_at'))
            ->groups($lead ? [
                Group::make('object_id')
                    ->label(__('gshome.register.columns.object'))
                    ->collapsible()
                    ->getTitleFromRecordUsing(fn (ListingPin $pin): string => '№'.$pin->object_id.' · '.($pin->object->address ?? '—'))
                    ->getDescriptionFromRecordUsing(fn (ListingPin $pin): string => collect([
                        $pin->object?->external_id ? __('gshome.register.columns.owner_listing').': '.$pin->object->external_id : null,
                        $pin->object?->owner_phone,
                        __('gshome.register.agents', ['count' => $pin->object?->activePins()->count() ?? 0]),
                    ])->filter()->implode(' · ')),
            ] : [])
            ->defaultGroup($lead ? 'object_id' : null)
            ->groupingSettingsHidden()
            ->columns(self::columns($lead))
            ->filters([
                Filter::make('taken')
                    ->schema([
                        DatePicker::make('from')->label(__('gshome.register.from')),
                        DatePicker::make('until')->label(__('gshome.register.until')),
                    ])
                    // Условие ставит Register::query — тот же фильтр уходит в Excel.
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('agent')->label(__('gshome.register.columns.agent'))
                    ->options(fn (): array => OrgAccess::visibleUsers($viewer)->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query): Builder => $query)
                    ->visible($lead),
            ])
            ->headerActions([
                Action::make('export')
                    ->label(__('gshome.register.export'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn (): StreamedResponse => $this->export()),
            ])
            ->recordActions([
                $this->editAction(),
                Action::make('history')
                    ->label(__('gshome.register.history'))
                    ->icon(Heroicon::OutlinedClock)
                    ->color('gray')
                    ->modalHeading(__('gshome.register.history'))
                    ->modalSubmitAction(false)
                    ->modalContent(fn (ListingPin $pin): View => view('filament.register.history', [
                        'entries' => $this->history($pin),
                        'original' => ['address' => $pin->object?->address],
                    ])),
            ])
            ->paginated([25, 50, 100]);
    }

    /**
     * Колонки «Драйва»: те же на странице активности сотрудника (App\Livewire\AgentDrive).
     *
     * @return list<TextColumn>
     */
    public static function columns(bool $withAgent): array
    {
        // Только номер: кто выложил — в Excel (19.12.2026).
        $postings = fn (ListingPin $pin, Portal $portal): ?string => collect(Register::postings($pin, $portal))
            ->pluck('number')->implode("\n") ?: null;

        return [
            TextColumn::make('object_id')->label(__('gshome.register.columns.object'))->prefix('№')
                ->description(fn (ListingPin $pin): ?string => $pin->review_since === null ? null : __('retention.on_review'))
                ->url(fn (ListingPin $pin): string => ListingView::getUrl(['listing' => $pin->listing_id])),
            TextColumn::make('taken_at')->label(__('gshome.register.columns.taken_at'))
                ->state(fn (ListingPin $pin): ?string => Register::takenAt($pin)?->format('d.m.Y')),
            TextColumn::make('published_at')->label(__('gshome.register.columns.published_at'))
                ->state(fn (ListingPin $pin): ?string => Register::publishedAt($pin)?->format('d.m.Y'))->placeholder('—'),
            TextColumn::make('myhome')->label('MyHome')
                ->state(fn (ListingPin $pin): ?string => $postings($pin, Portal::MyHome))->placeholder('—')->wrap(),
            TextColumn::make('ss')->label('SS.GE')
                ->state(fn (ListingPin $pin): ?string => $postings($pin, Portal::SsGe))->placeholder('—')->wrap(),
            TextColumn::make('object.external_id')->label(__('gshome.register.columns.owner_listing'))
                ->url(fn (ListingPin $pin): ?string => $pin->object?->source_url, true)->placeholder('—'),
            TextColumn::make('object.owner_phone')->label(__('gshome.register.columns.owner_phone'))->placeholder('—'),
            TextColumn::make('object.address')->label(__('gshome.register.columns.listing_address'))->placeholder('—')->wrap()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('register_address')->label(__('gshome.register.columns.address'))
                ->state(fn (ListingPin $pin): ?string => Register::address($pin))->placeholder('—')->wrap(),
            TextColumn::make('owner_price')->label(__('gshome.register.columns.owner_price'))
                ->state(fn (ListingPin $pin): ?string => Register::ownerPrice($pin))->placeholder('—'),
            TextColumn::make('agreed_price')->label(__('gshome.register.columns.agreed_price'))
                ->state(fn (ListingPin $pin): ?string => Register::agreedPrice($pin))->placeholder('—'),
            TextColumn::make('commission')->label(__('gshome.register.columns.commission'))
                ->state(fn (ListingPin $pin): ?string => Register::commission($pin))->placeholder('—'),
            TextColumn::make('holder.name')->label(__('gshome.register.columns.agent'))->visible($withAgent),
        ];
    }

    /** @return array{from?: ?string, until?: ?string, agent?: ?int} */
    private function registerFilters(): array
    {
        $state = $this->tableFilters ?? [];
        $agent = $state['agent']['value'] ?? null;

        return [
            'from' => is_string($state['taken']['from'] ?? null) ? $state['taken']['from'] : null,
            'until' => is_string($state['taken']['until'] ?? null) ? $state['taken']['until'] : null,
            'agent' => $this->isLead() && is_numeric($agent) ? (int) $agent : null,
        ];
    }

    private function editAction(): Action
    {
        $pins = app(Pins::class);
        $currencies = array_combine(config('crm.currencies'), config('crm.currencies'));

        return Action::make('edit')
            ->label(__('gshome.register.edit'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (ListingPin $pin): bool => $pins->canManage($pin, $this->viewer()))
            ->modalHeading(fn (ListingPin $pin): string => __('gshome.register.edit_heading', ['object' => $pin->object_id]))
            ->schema([
                Textarea::make('register_address')->label(__('gshome.register.columns.address'))->rows(2)->maxLength(500)
                    ->helperText(fn (ListingPin $pin): string => __('gshome.register.listing_address_hint', ['address' => $pin->object->address ?? '—'])),
                TextInput::make('owner_price')->label(__('gshome.register.columns.owner_price'))->numeric()->minValue(0.01),
                Select::make('owner_currency')->label(__('gshome.crm.pins.agreed_currency'))->options($currencies)
                    ->required(fn (Get $get): bool => filled($get('owner_price'))),
                TextInput::make('agreed_price')->label(__('gshome.register.columns.agreed_price'))->numeric()->minValue(0.01)
                    ->required(fn (Get $get): bool => filled($get('commission_kind'))),
                Select::make('agreed_currency')->label(__('gshome.crm.pins.agreed_currency'))->options($currencies)
                    ->required(fn (Get $get): bool => filled($get('agreed_price'))),
                Select::make('commission_kind')->label(__('gshome.register.columns.commission'))->options(CommissionKind::class)->live()
                    ->required(fn (Get $get): bool => filled($get('agreed_price'))),
                TextInput::make('commission_percent')->label(__('gshome.crm.pins.commission_percent'))->numeric()->minValue(1)->maxValue(100)
                    ->visible(fn (Get $get): bool => in_array(CommissionKind::valueOf($get('commission_kind')), ['percent', 'percent_months'], true))->required(),
                TextInput::make('commission_months')->label(__('gshome.crm.pins.commission_months'))->numeric()->minValue(1)
                    ->visible(fn (Get $get): bool => CommissionKind::valueOf($get('commission_kind')) === 'percent_months')->required(),
                TextInput::make('commission_amount')->label(__('gshome.crm.pins.commission_amount'))->numeric()->minValue(0.01)
                    ->visible(fn (Get $get): bool => CommissionKind::valueOf($get('commission_kind')) === 'fixed')->required(),
                TextInput::make('commission_note')->label(__('gshome.crm.pins.commission_note'))->maxLength(100)
                    ->visible(fn (Get $get): bool => CommissionKind::valueOf($get('commission_kind')) === 'other')->required(),
            ])
            ->fillForm(fn (ListingPin $pin): array => [
                'register_address' => $pin->register_address ?? $pin->object?->address,
                'owner_price' => $pin->owner_price,
                'owner_currency' => $pin->owner_currency ?? $pin->agreed_currency ?? 'USD',
                'agreed_price' => $pin->agreed_price,
                'agreed_currency' => $pin->agreed_currency ?? ($pin->direction === Direction::Rent ? 'GEL' : 'USD'),
                'commission_kind' => $pin->commission_kind?->value,
                'commission_percent' => $pin->commission_percent,
                'commission_months' => $pin->commission_months,
                'commission_amount' => $pin->commission_amount,
                'commission_note' => $pin->commission_note,
            ])
            ->action(function (ListingPin $pin, array $data) use ($pins): void {
                try {
                    $pins->saveRegister($pin, $data, $this->viewer());
                    Notification::make()->title(__('gshome.register.saved'))->success()->send();
                } catch (CrmForbidden $e) {
                    Notification::make()->title($pins->refusal($e, $this->viewer(), 'gshome.crm.pins.agreement_invalid'))->danger()->send();
                }
            });
    }

    /**
     * Правки участия: кто, когда, поле — было → стало. Сначала новые.
     *
     * @return list<array{at: string, by: ?string, changes: array<string, array{0: ?string, 1: ?string}>}>
     */
    private function history(ListingPin $pin): array
    {
        return Activity::query()
            ->where('subject_type', $pin->getMorphClass())
            ->where('subject_id', $pin->getKey())
            ->whereIn('event', [Journal::PIN_REGISTER_EDITED, Journal::PIN_AGREEMENT_SAVED])
            ->with('causer')
            ->latest('id')
            ->get()
            ->map(function (Activity $a): array {
                $changes = $a->properties->get('changes');
                $causer = $a->causer;

                return [
                    'at' => $a->created_at?->copy()->setTimezone(Register::TIMEZONE)->format('d.m.Y H:i') ?? '',
                    'by' => $causer instanceof User ? $causer->name : null,
                    'changes' => is_array($changes) ? $changes : [],
                ];
            })
            ->values()
            ->all();
    }

    /** Excel с теми же фильтрами и правами, что экран; одна строка на участие. */
    public function export(): StreamedResponse
    {
        $query = Register::query($this->viewer(), $this->registerFilters())
            ->orderBy('listing_pins.object_id')->orderBy('listing_pins.id');

        return response()->streamDownload(function () use ($query): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(Register::exportHeader()));
            $query->chunk(200, function ($pins) use ($writer): void {
                foreach ($pins as $pin) {
                    $writer->addRow(Row::fromValues(Register::exportRow($pin)));
                }
            });
            $writer->close();
        }, 'drive-'.now(Register::TIMEZONE)->format('Y-m-d').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
