<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitResult extends Model
{
    use HasFactory;

    protected $table = 'visit_results';

    protected $fillable = [
        'pasien_id',
        'faskes_id',
        'visit_type',
        'visit_date',
        'visit_number',
        'mangkir',
        'general_condition',
        'mangkir_visit_type',
        'mangkir_date',
        'information_date',
        'collection_method',
        'mangkir_cause',
        'conclusion',
        'findings',
        'follow_up',
        'investigation_status',
        'respondent_name',
        'respondent_relation',
        'location_detail',
        'latitude',
        'longitude',
        'location_source',
        'user_id',
    ];

    protected $casts = [
        'visit_date' => 'date',
        'visit_number' => 'integer',
        'mangkir_date' => 'date',
        'information_date' => 'date',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
    ];

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class);
    }

    public function faskes(): BelongsTo
    {
        return $this->belongsTo(Faskes::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
