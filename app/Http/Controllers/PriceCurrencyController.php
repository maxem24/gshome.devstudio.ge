<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Валюта цен на экранах: USD или GEL, выбор пишется на сотрудника (решение 17.12.2026). */
final class PriceCurrencyController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $currency = $request->validate(['currency' => ['required', 'in:USD,GEL']])['currency'];
        $user->update(['price_currency' => $currency]);

        return back();
    }
}
