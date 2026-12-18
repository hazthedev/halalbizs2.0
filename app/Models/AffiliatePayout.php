<?php

namespace App\Models;

use App\Enums\AffiliatePayoutStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A creator's affiliate withdrawal request (M2.5 follow-up).
 * Paid/rejected is activity-logged: the causer is the acting admin (HB-DEC-1204a).
 */
class AffiliatePayout extends Model
{
    use LogsActivity;

    protected $fillable = [
        'affiliate_id', 'amount_sen', 'status', 'bank_snapshot', 'reference', 'requested_at', 'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AffiliatePayoutStatus::class,
            'amount_sen' => 'integer',
            'bank_snapshot' => 'encrypted:array', // HB-G198
            'requested_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // bank_snapshot stays out of the log: it is encrypted personal data.
        return LogOptions::defaults()
            ->logOnly(['status', 'amount_sen', 'reference'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }
}
