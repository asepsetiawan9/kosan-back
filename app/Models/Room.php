<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Room extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Status kamar yang TIDAK boleh tampil di web publik.
     * Kamar terisi disembunyikan demi privasi penghuni; maintenance karena tidak layak sewa.
     */
    public const PUBLIC_HIDDEN_STATUSES = ['terisi', 'maintenance'];

    /**
     * Status kamar yang boleh difilter secara eksplisit dari endpoint publik.
     */
    public const PUBLIC_FILTERABLE_STATUSES = ['kosong', 'dipesan'];

    protected $fillable = [
        'property_id',
        'owner_id',
        'room_number',
        'name',
        'type',
        'base_price',
        'description',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(RoomImage::class)->orderBy('is_primary', 'desc')->orderBy('order', 'asc');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(RoomImage::class)->ofMany([
            'is_primary' => 'max',
            'order' => 'min',
        ]);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Facility::class, 'facility_room')->withTimestamps();
    }

    public function tenancies(): HasMany
    {
        return $this->hasMany(Tenancy::class);
    }

    public function activeTenancy(): HasOne
    {
        return $this->hasOne(Tenancy::class)->where('status', 'aktif');
    }

    public function isAvailable(): bool
    {
        return $this->status === 'kosong';
    }

    /**
     * Scope: hanya kamar yang boleh tampil di web publik (bukan terisi / maintenance).
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::PUBLIC_HIDDEN_STATUSES);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class)->orderBy('created_at', 'desc');
    }
}
