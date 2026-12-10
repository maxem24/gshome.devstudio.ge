<?php

namespace App\Http\Controllers;

use App\Telegram\UpdateHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Webhook бота. Секрет — заголовок Telegram; пустой секрет в настройках закрывает маршрут совсем. */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, UpdateHandler $handler): Response
    {
        $secret = (string) config('telegram.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }

        try {
            $update = $request->json()->all();
            $id = $update['update_id'] ?? null;

            // Telegram может повторить доставку: обрабатываем update_id один раз (сутки).
            if (is_int($id) && Cache::add("tg:update:{$id}", 1, 86400)) {
                $handler->handle($update);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return response()->noContent(200);
    }
}
