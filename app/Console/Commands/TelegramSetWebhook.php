<?php

namespace App\Console\Commands;

use App\Telegram\TelegramClient;
use App\Telegram\TelegramError;
use Illuminate\Console\Command;

class TelegramSetWebhook extends Command
{
    protected $signature = 'telegram:webhook';

    protected $description = 'Зарегистрировать webhook бота в Telegram';

    public function handle(TelegramClient $client): int
    {
        $secret = (string) config('telegram.webhook_secret');
        if (! $client->enabled()) {
            $this->error('TELEGRAM_BOT_TOKEN не задан.');

            return self::FAILURE;
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secret) !== 1) {
            $this->error('TELEGRAM_WEBHOOK_SECRET должен быть 1–256 символов A-Za-z0-9_-.');

            return self::FAILURE;
        }

        try {
            $client->setWebhook(route('telegram.webhook'), $secret, ['message', 'callback_query', 'my_chat_member']);
        } catch (TelegramError $e) {
            $this->error('setWebhook: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Webhook установлен: '.route('telegram.webhook'));

        return self::SUCCESS;
    }
}
