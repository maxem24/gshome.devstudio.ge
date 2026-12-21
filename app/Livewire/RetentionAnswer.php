<?php

namespace App\Livewire;

use App\Crm\Exceptions\CrmForbidden;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\RetentionQuestion;
use App\Retention\RetentionChecks;
use App\Retention\RetentionClosed;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Вопрос о сроке хранения с кнопками ответа: на странице «Проверка», в карточке объекта и клиента. */
final class RetentionAnswer extends Component
{
    #[Locked]
    public string $type;

    #[Locked]
    public int $record;

    /** Есть ли что показать: без этого карточка рисовала бы пустую рамку. */
    public static function shownFor(string $type, int $record, User $viewer): bool
    {
        $check = self::find($type, $record);

        return $check !== null && app(RetentionChecks::class)->canAnswer($check, $viewer);
    }

    public function answer(string $answer): void
    {
        $check = $this->check();
        try {
            if ($check === null || ! array_key_exists($answer, RetentionQuestion::answersFor($check))) {
                throw new RetentionClosed;
            }
            app(RetentionChecks::class)->answer($check, $answer, $this->viewer());
            Notification::make()->title(__('retention.saved.'.$answer))->success()->send();
            $this->dispatch('retention-answered');
        } catch (RetentionClosed) {
            Notification::make()->title(__('retention.closed'))->warning()->send();
        } catch (CrmForbidden) {
            Notification::make()->title(__('retention.forbidden'))->danger()->send();
        }
    }

    public function render(): View
    {
        $check = $this->check();
        $checks = app(RetentionChecks::class);
        $can = $check !== null && $checks->canAnswer($check, $this->viewer());

        return view('livewire.retention-answer', [
            'check' => $can ? $check : null,
            'text' => $can ? (new RetentionQuestion($check))->text(app()->getLocale()) : null,
            'answers' => $can ? array_filter(
                RetentionQuestion::answersFor($check),
                fn (string $answer): bool => match ($answer) {
                    RetentionChecks::SNOOZE => $checks->canSnooze($check, $this->viewer()),
                    RetentionChecks::GONE => $check->status !== RetentionCheck::GONE,
                    default => true,
                },
                ARRAY_FILTER_USE_KEY,
            ) : [],
            'editUrl' => $can && $check->needs_tag ? ClientResource::getUrl('edit', ['record' => $check->subject_id]) : null,
        ]);
    }

    private function check(): ?RetentionCheck
    {
        return self::find($this->type, $this->record);
    }

    private static function find(string $type, int $record): ?RetentionCheck
    {
        return RetentionCheck::query()->open()->where('subject_type', $type)->where('subject_id', $record)->first();
    }

    private function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
