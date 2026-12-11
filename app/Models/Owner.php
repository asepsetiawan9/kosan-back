<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Owner extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'npwp',
        'address',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'notes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function getTotalRoomsAttribute(): int
    {
        return $this->relationLoaded('rooms')
            ? $this->rooms->count()
            : $this->rooms()->count();
    }

    public function getOccupiedRoomsAttribute(): int
    {
        return $this->relationLoaded('rooms')
            ? $this->rooms->where('status', 'terisi')->count()
            : $this->rooms()->where('status', 'terisi')->count();
    }

    public function getAvailableRoomsAttribute(): int
    {
        return $this->relationLoaded('rooms')
            ? $this->rooms->where('status', 'kosong')->count()
            : $this->rooms()->where('status', 'kosong')->count();
    }
}

