<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentPromiseRequest;
use App\Http\Resources\PaymentPromiseResource;
use App\Models\Invoice;
use App\Models\PaymentPromise;
use App\Support\DoorSearch;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentPromiseController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        PaymentPromise::where('status', 'aktif')
            ->whereDate('promised_date', '<', Carbon::today())
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'lunas'))
            ->update(['status' => 'diingkari']);

        $query = PaymentPromise::with(['invoice', 'tenancy.room.property'])
            ->orderBy('promised_date', 'asc')
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('property_id')) {
            $propertyId = $request->string('property_id')->toString();
            $query->whereHas('tenancy.room', fn ($rq) => $rq->where('property_id', $propertyId));
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($q) use ($search) {
                $q->whereHas('tenancy', function ($tq) use ($search) {
                    $tq->where('tenant_name', 'like', "%{$search}%")
                        ->orWhere('tenant_phone', 'like', "%{$search}%")
                        ->orWhereHas('room', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $search, includeProperty: true));
                })->orWhereHas('invoice', function ($iq) use ($search) {
                    $iq->where('invoice_number', 'like', "%{$search}%");
                });
            });
        }

        $perPage = (int) $request->get('per_page', 20);
        return PaymentPromiseResource::collection($query->paginate($perPage));
    }

    public function store(StorePaymentPromiseRequest $request, string $invoiceId): JsonResponse
    {
        $invoice = Invoice::find($invoiceId);
        if (!$invoice) {
            throw ValidationException::withMessages(['invoice' => ['Data tagihan tidak ditemukan.']]);
        }

        if ($invoice->status === 'lunas') {
            throw ValidationException::withMessages(['invoice' => ['Tagihan sudah lunas, tidak memerlukan janji bayar.']]);
        }

        $data = $request->validated();

        $promise = DB::transaction(function () use ($invoice, $data, $request) {
            // Nonaktifkan janji aktif sebelumnya pada invoice yang sama
            PaymentPromise::where('invoice_id', $invoice->id)
                ->where('status', 'aktif')
                ->delete();

            return PaymentPromise::create([
                'invoice_id' => $invoice->id,
                'tenancy_id' => $invoice->tenancy_id,
                'promised_date' => $data['promised_date'],
                'promised_amount' => $data['promised_amount'] ?: $invoice->remaining_amount,
                'notes' => $data['notes'] ?? null,
                'status' => 'aktif',
                'created_by' => $request->user()?->id,
            ]);
        });

        $promise->load(['invoice', 'tenancy.room']);

        return response()->json([
            'message' => 'Janji bayar berhasil dicatat.',
            'data' => new PaymentPromiseResource($promise),
        ], 201);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:aktif,ditepati,diingkari'],
        ]);

        $promise = PaymentPromise::find($id);
        if (!$promise) {
            throw ValidationException::withMessages(['promise' => ['Data janji bayar tidak ditemukan.']]);
        }

        $promise->update(['status' => $validated['status']]);
        $promise->load(['invoice', 'tenancy.room']);

        return response()->json([
            'message' => 'Status janji bayar berhasil diperbarui.',
            'data' => new PaymentPromiseResource($promise),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $promise = PaymentPromise::find($id);
        if (!$promise) {
            throw ValidationException::withMessages(['promise' => ['Data janji bayar tidak ditemukan.']]);
        }

        $promise->delete();

        return response()->json([
            'message' => 'Janji bayar berhasil dihapus.',
        ]);
    }
}

