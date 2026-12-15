<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Presence\Presence;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Сигнал присутствия открытой страницы панели (раз в минуту; resources/views/filament/presence.blade.php). */
class PresenceController
{
    public function __invoke(Request $request, Presence $presence): Response
    {
        $data = $request->validate([
            'tab' => ['required', 'string', 'max:40'],
            'path' => ['required', 'string', 'max:2000'],
            'title' => ['nullable', 'string', 'max:500'],
            'idle' => ['required', 'boolean'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $presence->beat($user, $data['tab'], $data['path'], $data['title'] ?? null, (bool) $data['idle']);

        return response()->noContent();
    }
}
