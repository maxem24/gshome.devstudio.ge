<?php

namespace App\Notifications;

use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Task;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Исполнителю поставили задачу. Формат — база Filament, чтобы лежало в его колокольчике. */
final class TaskAssigned extends BaseNotification implements ToTelegram
{
    public function __construct(public readonly Task $task, public readonly User $author) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->canReceiveTelegram() ? ['database', TelegramChannel::class] : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $locale = $notifiable->locale->value;

        return Notification::make()
            ->title(__('gshome.crm.tasks.assigned', ['author' => $this->author->name], $locale))
            ->body($this->task->body)
            ->getDatabaseMessage();
    }

    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $task = Task::query()->find($this->task->id);
        if ($task === null || $task->status !== 'open') {
            return null;
        }

        $locale = $notifiable->locale->value;
        $url = TaskResource::getUrl('index');

        return new OutgoingMessage(
            e(__('gshome.crm.tasks.assigned', ['author' => $this->author->name], $locale))."\n"
            .($task->due_at === null ? '' : e(__('gshome.crm.tasks.due', [], $locale)).': '.$task->due_at->copy()->timezone(config('crm.timezone'))->format('d.m.Y H:i')."\n")
            .'<a href="'.e($url).'">'.e(__('telegram.personal.open_tasks', [], $locale)).'</a>',
        );
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $task = Task::query()->find($payload['task_id'] ?? null);
        $author = User::query()->find($payload['author_id'] ?? null);

        return $task === null || $author === null ? null : new self($task, $author);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['task_id' => $this->task->id, 'author_id' => $this->author->id];
    }
}
