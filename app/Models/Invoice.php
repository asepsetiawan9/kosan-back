<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'tenancy_id',
        'invoice_number',
        'period',
        'total_amount',
        'paid_amount',
        'status',
        'due_date',
        'due_date_2',
        'due_date_3',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'due_date_2' => 'date',
            'due_date_3' => 'date',
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
        ];
    }

    public function tenancy(): BelongsTo
    {
        return $this->belongsTo(Tenancy::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function paymentPromises(): HasMany
    {
        return $this->hasMany(PaymentPromise::class)->orderBy('created_at', 'desc');
    }

    public function activePromise(): HasOne
    {
        return $this->hasOne(PaymentPromise::class)->where('status', 'aktif')->latestOfMany();
    }

    public function getRemainingAmountAttribute(): float
    {
        $remaining = (float) $this->total_amount - (float) $this->paid_amount;
        return max(0.0, $remaining);
    }

    public function getDueStageAttribute(): string
    {
        if ($this->status === 'lunas') {
            return 'lunas';
        }

        $today = Carbon::today();
        $d3 = $this->due_date_3 ? Carbon::parse($this->due_date_3)->startOfDay() : null;
        $d2 = $this->due_date_2 ? Carbon::parse($this->due_date_2)->startOfDay() : null;
        $d1 = $this->due_date ? Carbon::parse($this->due_date)->startOfDay() : null;

        if ($d3 && $today->greaterThanOrEqualTo($d3)) {
            return 'jt_3';
        }
        if ($d2 && $today->greaterThanOrEqualTo($d2)) {
            return 'jt_2';
        }
        if ($d1 && $today->greaterThanOrEqualTo($d1)) {
            return 'jt_1';
        }

        return 'sebelum_jt';
    }

    public function isPaid(): bool
    {
        return $this->status === 'lunas';
    }

    public function billingLogs(): HasMany
    {
        return $this->hasMany(BillingLog::class);
    }
}
