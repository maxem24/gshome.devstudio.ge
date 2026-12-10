<?php

namespace App\Console\Commands;

use App\Telegram\TelegramClient;
use App\Telegram\TelegramError;
use App\Telegram\UpdateHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Локальная замена webhook: длинный опрос getUpdates. Не работает, пока у бота установлен webhook. */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--once : Один запрос getUpdates и выход}';

    protected $description = 'Принимать обновления Telegram опросом (локальная среда)';

    private const OFFSET_KEY = 'tg:poll:offset';

    public function handle(TelegramClient $client, UpdateHandler $handler): int
    {
        if (! $client->enabled()) {
            $this->error('TELEGRAM_BOT_TOKEN не задан.');

            return self::FAILURE;
        }

        $once = (bool) $this->option('once');

        do {
            try {
                $updates = $client->getUpdates((int) Cache::get(self::OFFSET_KEY, 0), $once ? 0 : 25);
            } catch (TelegramError $e) {
                report($e);
                $this->error('getUpdates: '.$e->getMessage());
                if ($once) {
                    return self::FAILURE;
                }
                sleep(5);

                continue;
            }

            foreach ($updates as $update) {
                try {
                    $handler->handle($update);
                } catch (Throwable $e) {
                    report($e);
                }

                $id = $update['update_id'] ?? null;
                if (is_int($id)) {
                    Cache::forever(self::OFFSET_KEY, $id + 1);
                }
            }
        } while (! $once);

        return self::SUCCESS;
    }
}
