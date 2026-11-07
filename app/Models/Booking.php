<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Booking extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'room_id',
        'name',
        'phone',
        'email',
        'ktp_file',
        'requested_move_in',
        'offered_price',
        'agreed_price',
        'negotiation_notes',
        'status',
        'rejection_reason',
        'expires_at',
    ];

    protected $casts = [
        'requested_move_in' => 'date',
        'offered_price' => 'decimal:2',
        'agreed_price' => 'decimal:2',
        'expires_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function negotiations(): HasMany
    {
        return $this->hasMany(BookingNegotiation::class)->orderBy('created_at', 'desc');
    }
}
