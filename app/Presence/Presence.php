<?php

namespace App\Presence;

use App\Models\PageVisit;
use App\Models\User;
use App\Models\UserSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Активность сотрудников (решение 15.12.2026, docs/GSHome/20_Активность.md).
 *
 * Открытая страница панели шлёт сигнал раз в минуту (resources/views/filament/presence.blade.php):
 * вкладка, адрес, заголовок, «неактивен». Сессия — от входа до выхода или до пропажи сигнала
 * дольше TIMEOUT. Только место в системе: ни IP, ни геолокации.
 */
final class Presence
{
    /** Сигнала нет дольше — человек пропал: сессия закрывается временем последнего сигнала. */
    public const TIMEOUT_SECONDS = 300;

    /** «В сети» — сигнал был не позже этого. */
    public const ONLINE_SECONDS = 120;

    /** Больше этого между сигналами в активное время не засчитываем (сон ноутбука, троттлинг вкладки). */
    public const MAX_BEAT_SECONDS = 90;

    /** История хранится месяц. */
    public const KEEP_DAYS = 30;

    /** Ключ сессии Laravel с id открытой сессии активности. */
    private const SESSION_KEY = 'presence.session_id';

    public function login(User $user, ?CarbonInterface $now = null): UserSession
    {
        $now ??= now();
        $session = UserSession::query()->create(['user_id' => $user->id, 'started_at' => $now, 'last_seen_at' => $now]);
        session()->put(self::SESSION_KEY, $session->id);

        return $session;
    }

    public function logout(User $user, ?CarbonInterface $now = null): void
    {
        $session = $this->current($user);
        if ($session !== null) {
            $session->update(['ended_at' => $now ?? now(), 'end_reason' => 'logout']);
        }
        session()->forget(self::SESSION_KEY);
    }

    /** Сигнал страницы: продлевает сессию (или открывает новую после пропажи) и пишет страницу вкладки. */
    public function beat(User $user, string $tab, string $path, ?string $title, bool $idle, ?CarbonInterface $now = null): void
    {
        $now ??= now();
        $tab = Str::limit(preg_replace('/[^A-Za-z0-9_-]/', '', $tab) ?: 'tab', 40, '');
        $path = self::path($path);
        $label = self::label($path, $title);

        DB::transaction(function () use ($user, $tab, $path, $label, $idle, $now): void {
            $session = $this->current($user);
            if ($session !== null && $session->last_seen_at->lt($now->copy()->subSeconds(self::TIMEOUT_SECONDS))) {
                $session->update(['ended_at' => $session->last_seen_at, 'end_reason' => 'timeout']);
                $session = null;
            }
            $session ??= $this->login($user, $now);
            $session->update(['last_seen_at' => $now]);

            /** @var ?PageVisit $visit */
            $visit = $session->visits()->where('tab', $tab)->latest('id')->first();
            if ($visit !== null && $visit->path === $path) {
                $delta = min(max(0, (int) $visit->last_seen_at->diffInSeconds($now)), self::MAX_BEAT_SECONDS);
                $visit->update([
                    'last_seen_at' => $now,
                    'idle' => $idle,
                    'active_seconds' => $visit->active_seconds + ($idle ? 0 : $delta),
                    'label' => $label,
                ]);

                return;
            }

            PageVisit::query()->create([
                'user_session_id' => $session->id, 'user_id' => $user->id, 'tab' => $tab, 'path' => $path,
                'label' => $label, 'started_at' => $now, 'last_seen_at' => $now, 'idle' => $idle,
            ]);
        });
    }

    /** Закрыть пропавшие сессии и удалить историю старше месяца. Возвращает [закрыто, удалено]. */
    public function sweep(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $closed = UserSession::query()
            ->whereNull('ended_at')
            ->where('last_seen_at', '<', $now->copy()->subSeconds(self::TIMEOUT_SECONDS))
            ->update(['ended_at' => DB::raw('last_seen_at'), 'end_reason' => 'timeout']);
        $deleted = UserSession::query()->where('started_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->delete();

        return [$closed, (int) $deleted];
    }

    /**
     * Сейчас: в сети / неактивен / не в сети, где находится и с какого времени сессия.
     *
     * @return array{status: PresenceStatus, label: ?string, path: ?string, since: ?CarbonInterface, last_seen: ?CarbonInterface}
     */
    public function now(User $user, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $session = UserSession::query()->where('user_id', $user->id)->latest('id')->first();
        $recent = $now->copy()->subSeconds(self::ONLINE_SECONDS);
        $open = $session !== null && $session->ended_at === null && $session->last_seen_at->gte($recent);

        $visit = $open ? $session->visits()->where('last_seen_at', '>=', $recent)->orderBy('idle')->latest('last_seen_at')->latest('id')->first() : null;
        $status = match (true) {
            ! $open || $visit === null => PresenceStatus::Offline,
            $visit->idle => PresenceStatus::Idle,
            default => PresenceStatus::Online,
        };

        return [
            'status' => $status,
            'label' => $visit?->label,
            'path' => $visit?->path,
            'since' => $open ? $session->started_at : null,
            'last_seen' => $session === null ? null : ($session->ended_at ?? $session->last_seen_at),
        ];
    }

    private function current(User $user): ?UserSession
    {
        $id = session()->get(self::SESSION_KEY);
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return UserSession::query()->whereKey((int) $id)->where('user_id', $user->id)->whereNull('ended_at')->first();
    }

    /** Только путь и запрос своего сайта: чужой адрес или мусор — «/». */
    private static function path(string $raw): string
    {
        $parts = parse_url($raw);
        $path = is_array($parts) && isset($parts['path']) && str_starts_with($parts['path'], '/') ? $parts['path'] : '/';
        $query = is_array($parts) && isset($parts['query']) ? '?'.$parts['query'] : '';

        return Str::limit($path.$query, 500, '');
    }

    /** Понятная подпись: заголовок страницы без названия сайта; у объекта — с нашим номером. */
    private static function label(string $path, ?string $title): string
    {
        $title = trim((string) preg_replace('/\s+[-–—|]\s+JS Home\s*$/u', '', (string) $title));
        if (preg_match('#^/admin/listings/(\d+)(?:[/?]|$)#', $path, $m) === 1) {
            $title = __('gshome.activity.listing_label', ['id' => $m[1]]).($title !== '' ? ' · '.$title : '');
        }

        return Str::limit($title !== '' ? $title : $path, 300, '…');
    }
}
