<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\BookingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class BookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->user()?->isAdmin() || $request->routeIs('admin.*') || str_contains($request->path(), 'admin');

        $signedKtpUrl = null;
        if ($isAdmin) {
            try {
                $signedKtpUrl = app(BookingService::class)->generateSignedKtpUrl($this->resource);
            } catch (\Throwable) {
                $signedKtpUrl = null;
            }
        }

        $ktpMime = $this->resolveKtpMime();

        return [
            'id' => $this->id,
            'room_id' => $this->room_id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'requested_move_in' => $this->requested_move_in?->format('Y-m-d'),
            'offered_price' => $this->offered_price !== null ? (float) $this->offered_price : null,
            'agreed_price' => $this->agreed_price !== null ? (float) $this->agreed_price : null,
            'negotiation_notes' => $this->negotiation_notes,
            'status' => $this->status,
            'rejection_reason' => $this->rejection_reason,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'ktp_preview_url' => $signedKtpUrl,
            'ktp_mime' => $ktpMime,
            'room' => $this->whenLoaded('room', function () {
                return [
                    'id' => $this->room->id,
                    'room_number' => $this->room->room_number,
                    'name' => $this->room->name,
                    'type' => $this->room->type,
                    'base_price' => (float) $this->room->base_price,
                    'status' => $this->room->status,
                    'primary_image' => $this->room->primaryImage?->url ?: $this->room->primaryImage?->image_path,
                    'property' => $this->room->relationLoaded('property') && $this->room->property ? [
                        'id' => $this->room->property->id,
                        'name' => $this->room->property->name,
                    ] : null,
                ];
            }),
            'negotiations' => $this->whenLoaded('negotiations', function () {
                return $this->negotiations->map(function ($neg) {
                    return [
                        'id' => $neg->id,
                        'party' => $neg->party,
                        'offered_price' => (float) $neg->offered_price,
                        'notes' => $neg->notes,
                        'created_at' => $neg->created_at?->toIso8601String(),
                    ];
                });
            }),
        ];
    }

    private function resolveKtpMime(): ?string
    {
        $ktpPath = (string) ($this->ktp_file ?? '');
        if ($ktpPath === '') {
            return null;
        }

        try {
            if (Storage::disk('local')->exists($ktpPath)) {
                $detected = Storage::disk('local')->mimeType($ktpPath);
                if (is_string($detected) && $detected !== '') {
                    return $detected;
                }
            }
        } catch (\Throwable) {
            // Fall back to extension mapping
        }

        return match (strtolower(pathinfo($ktpPath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            default => 'application/octet-stream',
        };
    }
}
