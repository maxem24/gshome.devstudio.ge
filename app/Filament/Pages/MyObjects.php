<?php

namespace App\Filament\Pages;

use App\Access\OrgAccess;
use App\Enums\Direction;
use App\Enums\Role;
use App\Models\ListingPin;
use App\Models\User;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Listing;
use App\RealEstate\ListingQuery;
use App\RealEstate\RealEstateClient;
use BackedEnum;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

use function Filament\Support\original_request;

/** Мои объекты: активные закрепления; руководитель видит своих людей и может сузить до одного. */
class MyObjects extends Page
{
    /** Сколько карточек читаем за раз: у API нет выборки по списку id. */
    public const LIMIT = 50;

    protected string $view = 'filament.pages.my-objects';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    protected static ?string $slug = 'my-objects';

    protected static ?int $navigationSort = 2;

    /** Фильтр «агент» (только для руководителей); пусто — все видимые. */
    public ?int $agent = null;

    /** Номер: наш id объекта, номер MyHome или ss.ge. */
    public string $search = '';

    /** «Только эксклюзивы» аренды (спека 09.12): отдельный пункт меню открывает страницу с ним в адресе. */
    #[Url]
    public bool $exclusive = false;

    /** @return list<NavigationItem> */
    public static function getNavigationItems(): array
    {
        $exclusive = fn (): bool => original_request()->routeIs(static::getRouteName()) && original_request()->boolean('exclusive');
        $items = parent::getNavigationItems();
        foreach ($items as $item) {
            $item->isActiveWhen(fn (): bool => original_request()->routeIs(static::getRouteName()) && ! $exclusive());
        }

        return [
            ...$items,
            NavigationItem::make(__('gshome.crm.exclusive.nav_objects'))
                ->key(static::class.'.exclusive')
                ->group(static::getNavigationGroup())
                ->icon(Heroicon::OutlinedStar)
                ->sort(static::getNavigationSort())
                ->isActiveWhen($exclusive)
                ->visible(fn (): bool => self::seesRent())
                ->url(fn (): string => static::getUrl(['exclusive' => 1])),
        ];
    }

    /** Пункты эксклюзивов — у тех, кому видна аренда. */
    public static function seesRent(): bool
    {
        $user = Auth::user();

        return $user instanceof User && in_array(Direction::Rent, OrgAccess::directions($user), true);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('gshome.crm.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('gshome.crm.my_objects.title');
    }

    public function getTitle(): string
    {
        return __('gshome.crm.my_objects.title');
    }

    public function canFilterByAgent(): bool
    {
        return $this->viewer()->role !== Role::Agent;
    }

    /** @return array<int, string> id ⇒ имя людей, которых видит смотрящий */
    public function agentOptions(): array
    {
        return OrgAccess::visibleUsers($this->viewer())->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array{rows: list<array<string, mixed>>, error: ?string} */
    public function rows(): array
    {
        $viewer = $this->viewer();
        $digits = self::idDigits($this->search);
        $pins = ListingPin::query()->visibleTo($viewer)->with(['holder', 'object'])
            ->where('status', ListingPin::ACTIVE)
            ->whereIn('direction', array_map(fn ($d) => $d->value, OrgAccess::directions($viewer)))
            ->when($this->canFilterByAgent() && $this->agent !== null, fn ($q) => $q->where('user_id', $this->agent))
            ->when(trim($this->search) !== '' && $digits === null, fn ($q) => $q->whereRaw('0 = 1'))
            ->when($digits !== null, fn ($q) => $this->whereId($q, $digits))
            // Фильтр до LIMIT: эксклюзивы не должны теряться за 50 последними участиями.
            ->when($this->exclusive, fn ($q) => $q->where('direction', Direction::Rent->value)
                ->whereHas('object', fn ($o) => $o->whereNotNull('exclusive_at')))
            ->latest('last_activity_at')->latest('id')
            ->limit(self::LIMIT)->get();

        $cards = [];
        $error = null;
        if ($pins->isNotEmpty()) {
            $cards = app(RealEstateClient::class)->listingsByIds($pins->pluck('listing_id')->map(fn ($id): int => (int) $id)->all());
        }

        $rows = [];
        foreach ($pins as $pin) {
            $card = $cards[$pin->listing_id] ?? null;
            if ($card instanceof RealEstateException) {
                $error ??= $card;
                $card = null;
            }
            $listing = $card instanceof Listing ? $card : null;
            $rows[] = [
                'pin_id' => $pin->id,
                'listing_id' => $pin->listing_id,
                'url' => $listing !== null ? ListingView::getUrl(['listing' => $listing->id]) : null,
                'title' => $listing !== null ? ($listing->title ?? '—') : '—',
                'price' => $listing?->priceLabel(),
                'address' => $listing?->address,
                'facts' => $listing?->facts(),
                'direction' => $pin->direction->getLabel(),
                'holder' => $pin->holder->name,
                'exclusive' => $pin->direction === Direction::Rent && $pin->object?->exclusive_at !== null,
                'unavailable' => $listing === null,
            ];
        }

        return ['rows' => $rows, 'error' => $error?->userMessage()];
    }

    /** Цифры номера, если в строке только номер (пробелы и № можно). Иначе поиск не числовой. */
    public static function idDigits(string $search): ?string
    {
        $compact = preg_replace('/[\s№#]+/u', '', trim($search)) ?? '';

        return preg_match('/^\d{1,18}\z/', $compact) === 1 ? $compact : null;
    }

    /**
     * Наш номер объявления, id объекта в работе, номер публикации и объявления,
     * которые Real Estate нашёл по этому номеру (в том числе external_id портала).
     *
     * @param  Builder<ListingPin>  $query
     * @return Builder<ListingPin>
     */
    private function whereId(Builder $query, string $digits): Builder
    {
        $remote = $this->remoteListingIds($digits);

        return $query->where(function (Builder $w) use ($digits, $remote): void {
            $w->whereRaw('listing_id::text = ?', [$digits])
                ->orWhereRaw('object_id::text = ?', [$digits])
                ->orWhereExists(function ($pub) use ($digits): void {
                    $pub->selectRaw('1')
                        ->from('portal_publications')
                        ->whereColumn('portal_publications.listing_pin_id', 'listing_pins.id')
                        ->whereNull('portal_publications.deleted_at')
                        ->where(fn ($row) => $row->where('external_number', $digits)->orWhere('external_id', $digits));
                });
            if ($remote !== []) {
                $w->orWhereIn('listing_id', $remote);
            }
        });
    }

    /** @return list<int> */
    private function remoteListingIds(string $digits): array
    {
        try {
            $params = ListingQuery::params($this->viewer(), [], $digits);
            if ($params === null) {
                return [];
            }
            $page = app(RealEstateClient::class)->listings($params, null);

            return array_values(array_map(
                fn (Listing $listing): int => $listing->id,
                array_filter(
                    $page->listings,
                    fn (Listing $listing): bool => (string) $listing->id === $digits || $listing->externalId === $digits,
                ),
            ));
        } catch (Throwable) {
            return [];
        }
    }

    private function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
