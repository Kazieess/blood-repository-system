<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BloodUnit extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['creation_key', 'creation_hash'];

    protected function casts(): array
    {
        return ['collected_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime', 'version' => 'integer'];
    }

    /** Use the same effective state for unit details, linked units and aggregate reports. */
    public function scopeWithStockState(Builder $query, ?CarbonInterface $at = null): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('blood_units.*');
        }

        return $query->selectRaw(<<<'SQL'
            CASE
                WHEN status IN ('released', 'discarded') THEN status
                WHEN expires_at <= ? THEN 'expired'
                WHEN status = 'available' AND (
                    donation_id IS NULL OR verified_at IS NULL OR NOT EXISTS (
                        SELECT 1 FROM donations
                        WHERE donations.id = blood_units.donation_id AND donations.status = 'completed'
                    )
                ) THEN 'unverified'
                ELSE status
            END AS stock_state
            SQL, [$at ?? now()]);
    }

    public function scopeAvailable(Builder $query, ?CarbonInterface $at = null): Builder
    {
        return $query->where('status', 'available')->whereNotNull('verified_at')->where('expires_at', '>', $at ?? now())->whereHas('donation', fn ($source) => $source->where('status', 'completed'));
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }
}
