<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Номер продавца, который агент открыл на сайте вместо маски. Один на объявление Real Estate.
 *
 * @property int $listing_id
 * @property string $phone_e164
 * @property ?int $user_id
 */
#[Fillable(['listing_id', 'phone_e164', 'user_id'])]
class ListingPhone extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['listing_id' => 'integer', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
