<?php

namespace App\Filament\Pages;

use App\Models\PortalAccount;
use App\Models\User;
use App\Portals\CollectorBindings;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use App\RealEstate\Collector\BindingStatus;
use App\RealEstate\Collector\CollectorApiException;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;

/**
 * Мои порталы: свои логин и пароль MyHome и ss.ge. Публикуем от этого аккаунта.
 * Пароль в поле никогда не подставляется; пустой при сохранении — «оставить прежний».
 * Не в главном меню: пункт в меню пользователя (AdminPanelProvider).
 */
class MyPortals extends Page
{
    protected string $view = 'filament.pages.my-portals';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $slug = 'my-portals';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, string> портал ⇒ логин */
    public array $logins = [];

    /** @var array<string, string> портал ⇒ пароль, введённый сейчас; после сохранения сбрасывается */
    public array $passwords = [];

    /** Код привязки программы JS Home Pro, пока агент вводит его на маке (живёт 10 мин). */
    public ?string $code = null;

    public ?string $codeUntil = null;

    /** Unix-время, когда код перестаёт действовать: дальше его не показываем и не опрашиваем. */
    public ?int $codeExpiresAt = null;

    /** Публикуют те, у кого есть команда: агент и тимлид. Владельцам группы и компании страница не нужна. */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->role->hasTeam();
    }

    public function getTitle(): string
    {
        return __('gshome.portals.my.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('gshome.portals.my.title');
    }

    public function mount(): void
    {
        foreach (Portal::cases() as $portal) {
            $this->logins[$portal->value] = $this->account($portal)->login ?? '';
            $this->passwords[$portal->value] = '';
        }
    }

    /**
     * Введённый пароль сразу уходит из свойства: при ошибке проверки он иначе остался бы в снимке Livewire
     * (в HTML страницы). Поэтому проверяем локальную копию, а не свойство.
     */
    public function save(string $portal): void
    {
        $portal = $this->portal($portal);
        $hasAccount = $this->account($portal) !== null;
        $password = $this->passwords[$portal->value] ?? '';
        $this->passwords[$portal->value] = '';

        Validator::make(
            [
                'logins' => [$portal->value => $this->logins[$portal->value] ?? ''],
                'passwords' => [$portal->value => $password],
            ],
            [
                "logins.{$portal->value}" => ['required', 'string', 'max:255'],
                "passwords.{$portal->value}" => [$hasAccount ? 'nullable' : 'required', 'string', 'max:255'],
            ],
            [
                "logins.{$portal->value}.required" => __('validation.required', ['attribute' => __('gshome.portals.my.login')]),
                "passwords.{$portal->value}.required" => __('gshome.portals.my.password_required'),
            ],
        )->validate();

        // '0' — тоже пароль: пустым считаем только ''.
        app(PortalAccounts::class)->save($this->viewer(), $portal, $this->logins[$portal->value], $password === '' ? null : $password, $this->viewer());

        Notification::make()->success()->title(__('gshome.portals.my.saved'))->send();
    }

    public function recheck(string $portal): void
    {
        $account = $this->account($this->portal($portal));
        if ($account === null) {
            return;
        }

        app(PortalAccounts::class)->recheck($account, $this->viewer());
        Notification::make()->success()->title(__('gshome.portals.my.rechecking'))->send();
    }

    public function clear(string $portal): void
    {
        $portal = $this->portal($portal);
        $account = $this->account($portal);
        if ($account === null) {
            return;
        }

        app(PortalAccounts::class)->clear($account, $this->viewer());
        $this->logins[$portal->value] = '';
        $this->passwords[$portal->value] = '';
        Notification::make()->success()->title(__('gshome.portals.my.cleared'))->send();
    }

    /** Каждый запрос Livewire (в том числе опрос): истёкший код убрать до рендера — опрос прекращается. */
    public function hydrate(): void
    {
        if ($this->code !== null && $this->codeExpiresAt !== null && now()->getTimestamp() >= $this->codeExpiresAt) {
            $this->code = null;
        }
    }

    public function issueCode(): void
    {
        try {
            $issued = app(CollectorBindings::class)->issueCode($this->viewer());
        } catch (CollectorApiException $e) {
            Notification::make()->danger()->title(__($e->httpStatus === 429 ? 'gshome.portals.collector.too_many_codes' : 'gshome.portals.collector.site_unavailable'))->send();

            return;
        }
        $this->code = $issued['code'];
        $this->codeUntil = $issued['expires_at']->timezone(config('app.timezone'))->format('H:i');
        $this->codeExpiresAt = $issued['expires_at']->getTimestamp();
    }

    public function unbind(): void
    {
        try {
            app(CollectorBindings::class)->unbind($this->viewer());
        } catch (CollectorApiException) {
            Notification::make()->danger()->title(__('gshome.portals.collector.site_unavailable'))->send();

            return;
        }
        $this->code = null;
        Notification::make()->success()->title(__('gshome.portals.collector.unbound'))->send();
    }

    /**
     * Связка программы агента. Свежая — на каждый рендер страницы (её открывают редко): новая связка
     * сразу досылает учётки порталов на сайт. Сайт недоступен — null.
     */
    #[Computed]
    public function binding(): ?BindingStatus
    {
        try {
            $status = app(CollectorBindings::class)->reconcile($this->viewer());
        } catch (CollectorApiException) {
            return null;
        }
        if ($status->bound) {
            $this->code = null; // код использован
        }

        return $status;
    }

    /** Опрашиваем сервер, только пока какая-то учётка проверяется. */
    public function anyChecking(): bool
    {
        return $this->viewer()->portalAccounts()->where('status', PortalAccountStatus::Checking->value)->exists();
    }

    /** @return list<array{portal: Portal, name: string, account: ?PortalAccount, status: ?string, hint: ?string, checkedAt: ?string}> */
    public function cards(): array
    {
        $cards = [];
        foreach (Portal::cases() as $portal) {
            $account = $this->account($portal);
            $cards[] = [
                'portal' => $portal,
                'name' => __('gshome.portals.name.'.$portal->value),
                'account' => $account,
                'status' => $account === null ? null : $this->statusText($account),
                'hint' => $account?->status === PortalAccountStatus::PhoneNotApproved ? $this->phoneHint() : null,
                'checkedAt' => $account?->checked_at?->timezone(config('app.timezone'))->format('d.m H:i'),
            ];
        }

        return $cards;
    }

    /**
     * Причины отказа входа статус не хранит, поэтому у «вход не удался» один общий текст:
     * и неверный пароль, и нечитаемый сохранённый (после смены ключа) лечатся вводом пароля заново.
     */
    private function statusText(PortalAccount $account): string
    {
        return match ($account->status) {
            PortalAccountStatus::AuthFailed => __('gshome.portals.account_status.auth_failed_reenter'),
            // Вход прошёл, но сверять не с чем: номера нет в GS Home, а не на портале.
            PortalAccountStatus::PhoneNotApproved => app(PortalAccounts::class)->agentPhone($this->viewer()) === null
                ? __('gshome.portals.account_status.no_phone_in_gshome')
                : __('gshome.portals.account_status.phone_not_approved'),
            default => __('gshome.portals.account_status.'.$account->status->value),
        };
    }

    private function phoneHint(): string
    {
        $nine = app(PortalAccounts::class)->agentPhone($this->viewer());
        if ($nine === null) {
            return __('gshome.portals.account_status.phone_not_approved_no_phone');
        }

        $phone = sprintf('+995 %s %s %s %s', substr($nine, 0, 3), substr($nine, 3, 2), substr($nine, 5, 2), substr($nine, 7, 2));

        return __('gshome.portals.account_status.phone_not_approved_number', ['phone' => $phone]);
    }

    private function account(Portal $portal): ?PortalAccount
    {
        return app(PortalAccounts::class)->current($this->viewer(), $portal);
    }

    private function portal(string $value): Portal
    {
        return Portal::tryFrom($value) ?? abort(404);
    }

    private function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
