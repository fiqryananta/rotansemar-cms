<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MedicationPickup extends Model
{
    use HasFactory;

    protected $table = 'medication_pickups';

    protected $fillable = [
        'pasien_id',
        'faskes_id',
        'puskesmas_id',
        'scheduled_date',
        'pickup_number',
        'status',
        'actual_date',
        'transfer_date',
        'next_pickup_date',
        'death_date',
        'target_faskes_id',
        'is_outside_city',
        'notes',
    ];

    protected $casts = [
        'scheduled_date' => 'date',
        'pickup_number' => 'integer',
        'actual_date' => 'date',
        'transfer_date' => 'date',
        'next_pickup_date' => 'date',
        'death_date' => 'date',
        'is_outside_city' => 'boolean',
    ];

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class);
    }

    public function faskes(): BelongsTo
    {
        return $this->belongsTo(Faskes::class);
    }

    public function puskesmas(): BelongsTo
    {
        return $this->belongsTo(Puskesmas::class);
    }

    public function targetFaskes(): BelongsTo
    {
        return $this->belongsTo(Faskes::class, 'target_faskes_id');
    }

    /**
     * Sequence number of the next pickup for the given patient.
     */
    public static function nextPickupNumberFor(int $pasienId): int
    {
        $max = static::query()
            ->where('pasien_id', $pasienId)
            ->max('pickup_number');

        return $max === null ? static::query()->where('pasien_id', $pasienId)->count() + 1 : (int) $max + 1;
    }

    /**
     * Make sure this pickup has its sequence number ("pengambilan ke-").
     */
    public function ensurePickupNumber(): int
    {
        if ($this->pickup_number !== null) {
            return (int) $this->pickup_number;
        }

        $scheduledDate = $this->scheduled_date?->toDateString();

        $number = static::query()
            ->where('pasien_id', $this->pasien_id)
            ->where(function ($query) use ($scheduledDate) {
                $query->whereDate('scheduled_date', '<', $scheduledDate)
                    ->orWhere(function ($inner) use ($scheduledDate) {
                        $inner->whereDate('scheduled_date', $scheduledDate)
                            ->where('id', '<', $this->id);
                    });
            })
            ->count() + 1;

        $this->forceFill(['pickup_number' => $number])->save();

        return $number;
    }

    /**
     * Create (or reuse) the next scheduled pickup after a realization.
     */
    public function scheduleNextPickup(): ?self
    {
        if ($this->next_pickup_date === null) {
            return null;
        }

        $number = $this->ensurePickupNumber() + 1;
        $scheduledDate = $this->next_pickup_date->toDateString();

        $nextPickup = static::query()
            ->where('pasien_id', $this->pasien_id)
            ->whereDate('scheduled_date', $scheduledDate)
            ->first();

        if ($nextPickup === null) {
            $nextPickup = static::query()->create([
                'pasien_id' => $this->pasien_id,
                'scheduled_date' => $scheduledDate,
                'faskes_id' => $this->faskes_id,
                'puskesmas_id' => $this->puskesmas_id,
                'status' => 'menunggu',
                'pickup_number' => $number,
            ]);
        }

        if ($nextPickup->pickup_number === null) {
            $nextPickup->forceFill(['pickup_number' => $number])->save();
        }

        return $nextPickup;
    }
}
