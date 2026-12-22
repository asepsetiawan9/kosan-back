<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\AdminTenantDocumentController;
use App\Http\Controllers\Api\Admin\BillingController;
use App\Http\Controllers\Api\Admin\BillingTemplateController;
use App\Http\Controllers\Api\Admin\BookingApprovalController;
use App\Http\Controllers\Api\Admin\ComplaintController as AdminComplaintController;
use App\Http\Controllers\Api\Admin\PublicComplaintController as AdminPublicComplaintController;
use App\Http\Controllers\Api\Admin\ContractController;
use App\Http\Controllers\Api\Admin\DataImportController;
use App\Http\Controllers\Api\Admin\FacilityController;
use App\Http\Controllers\Api\Admin\InvoiceController;
use App\Http\Controllers\Api\Admin\OwnerController;
use App\Http\Controllers\Api\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Api\Admin\PaymentPromiseController;
use App\Http\Controllers\Api\Admin\PropertyController;
use App\Http\Controllers\Api\Admin\PropertyMediaController;
use App\Http\Controllers\Api\Admin\ReportController;
use App\Http\Controllers\Api\Admin\RoomController;
use App\Http\Controllers\Api\Admin\SiteSettingController;
use App\Http\Controllers\Api\Admin\TenancyController;
use App\Http\Controllers\Api\Admin\UserManagementController;
use App\Http\Controllers\Api\AuthController;

use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\Public\PublicBookingController;
use App\Http\Controllers\Api\Public\PublicComplaintController;
use App\Http\Controllers\Api\Public\PublicPropertyController;
use App\Http\Controllers\Api\Public\PublicRoomController;
use App\Http\Controllers\Api\Tenant\TenantAuthController;
use App\Http\Controllers\Api\Tenant\TenantComplaintController;
use App\Http\Controllers\Api\Tenant\TenantContractController;
use App\Http\Controllers\Api\Tenant\TenantDocumentController;
use App\Http\Controllers\Api\Tenant\TenantInvoiceController;
use App\Http\Controllers\Api\Tenant\TenantPaymentController;
use App\Http\Controllers\Api\Tenant\TenantProfileController;
use App\Http\Middleware\EnsurePasswordHasBeenChanged;
use App\Http\Middleware\EnsureUserIsAdmin;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public Authentication
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/tenant/login', [TenantAuthController::class, 'login'])->middleware('throttle:5,1');

// Public Catalog & Bookings
Route::prefix('public')->group(function () {
    Route::get('/site-settings', [SiteSettingController::class, 'index']);
    Route::get('/rooms', [PublicRoomController::class, 'index']);
    Route::get('/rooms/{id}', [PublicRoomController::class, 'show']);
    Route::get('/properties', [PublicPropertyController::class, 'index']);
    Route::get('/properties/{id}', [PublicPropertyController::class, 'show']);
    Route::post('/bookings', [PublicBookingController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/complaints', [PublicComplaintController::class, 'store'])->middleware('throttle:5,1');
});

// Payment Gateway Webhook (Signature verified & Idempotent)
Route::post('/webhook/payment/{provider}', [PaymentWebhookController::class, 'handle']);


// Temporary Signed URL for Protected KTP Access (5 min expiry)
Route::get('/admin/bookings/{id}/ktp', [BookingApprovalController::class, 'streamKtp'])
    ->name('admin.bookings.ktp.stream')
    ->middleware('signed');

// Temporary Signed URL for Protected Payment Proof Access (5 min expiry)
Route::get('/admin/payments/{id}/proof', [AdminPaymentController::class, 'streamProof'])
    ->name('admin.payments.proof.stream')
    ->middleware('signed');

// Temporary Signed URL for Protected Contract PDF Access (30 min expiry)
Route::get('/admin/contracts/{id}/stream', [ContractController::class, 'stream'])
    ->name('admin.contracts.stream')
    ->middleware('signed');

Route::get('/tenant/contracts/{id}/stream', [TenantContractController::class, 'stream'])
    ->name('tenant.contracts.stream')
    ->middleware('signed');

// Temporary Signed URL for Protected Tenant Documents Access (15 min expiry)
Route::get('/admin/tenants/{userId}/documents/{id}/stream', [AdminTenantDocumentController::class, 'stream'])
    ->name('admin.tenants.documents.stream')
    ->middleware('signed');

Route::get('/tenant/documents/{id}/stream', [TenantDocumentController::class, 'stream'])
    ->name('tenant.documents.stream')
    ->middleware('signed');

Route::get('/admin/tenancies/{id}/document', [TenancyController::class, 'streamDocument'])
    ->name('admin.tenancies.document.stream')
    ->middleware('signed');


// Authenticated Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Tenant Mandatory Password Change (Accessible even if must_change_password is true)
    Route::post('/tenant/change-password', [TenantAuthController::class, 'changePassword']);

    // Tenant Portal Routes (Protected by EnsurePasswordHasBeenChanged)
    Route::prefix('tenant')->middleware(EnsurePasswordHasBeenChanged::class)->group(function () {
        Route::get('/profile', [TenantProfileController::class, 'profile']);

        // Invoices & Payments
        Route::get('/invoices', [TenantInvoiceController::class, 'index']);
        Route::get('/invoices/{id}', [TenantInvoiceController::class, 'show']);
        Route::post('/invoices/{id}/pay', [TenantPaymentController::class, 'pay']);
        Route::post('/invoices/{id}/manual-pay', [TenantPaymentController::class, 'manualPay']);
        Route::get('/invoices/{id}/payments', [TenantPaymentController::class, 'payments']);
        Route::get('/payments', [TenantPaymentController::class, 'index']);

        // Complaints
        Route::get('/complaints', [TenantComplaintController::class, 'index']);
        Route::post('/complaints', [TenantComplaintController::class, 'store']);

        // Contracts
        Route::get('/contract', [TenantContractController::class, 'show']);
        Route::post('/contract/sign', [TenantContractController::class, 'sign']);

        // Profile & Identity Documents
        Route::patch('/profile/nik', [TenantDocumentController::class, 'updateNik']);
        Route::get('/documents', [TenantDocumentController::class, 'index']);
        Route::post('/documents', [TenantDocumentController::class, 'store']);
        Route::delete('/documents/{id}', [TenantDocumentController::class, 'destroy']);
    });

    // Admin Group
    Route::prefix('admin')->middleware(EnsureUserIsAdmin::class)->group(function () {
        // Tenants & Identity Documents Inspection
        Route::get('/tenants', [AdminTenantDocumentController::class, 'tenants']);
        Route::get('/tenants/{userId}/documents', [AdminTenantDocumentController::class, 'index']);
        Route::patch('/tenants/{userId}/documents/{id}/verify', [AdminTenantDocumentController::class, 'verify']);

        // Facilities
        Route::get('/facilities', [FacilityController::class, 'index']);
        Route::post('/facilities', [FacilityController::class, 'store']);
        Route::delete('/facilities/{id}', [FacilityController::class, 'destroy']);

        // Data Import & Template Excel
        Route::get('/import/template', [DataImportController::class, 'downloadTemplate']);
        Route::post('/import', [DataImportController::class, 'import']);

        // Properties
        Route::get('/properties', [PropertyController::class, 'index']);
        Route::post('/properties', [PropertyController::class, 'store']);
        Route::get('/properties/{id}', [PropertyController::class, 'show']);
        Route::put('/properties/{id}', [PropertyController::class, 'update']);
        Route::delete('/properties/{id}', [PropertyController::class, 'destroy']);
        Route::get('/properties/{propertyId}/media', [PropertyMediaController::class, 'index']);
        Route::post('/properties/{propertyId}/media', [PropertyMediaController::class, 'store']);
        Route::delete('/properties/{propertyId}/media/{mediaId}', [PropertyMediaController::class, 'destroy']);
        Route::put('/properties/{propertyId}/media/reorder', [PropertyMediaController::class, 'reorder']);
        Route::patch('/properties/{propertyId}/media/{mediaId}/featured', [PropertyMediaController::class, 'toggleFeatured']);

        // Owners
        Route::get('/owners', [OwnerController::class, 'index']);
        Route::post('/owners', [OwnerController::class, 'store']);
        Route::get('/owners/{id}', [OwnerController::class, 'show']);
        Route::put('/owners/{id}', [OwnerController::class, 'update']);
        Route::delete('/owners/{id}', [OwnerController::class, 'destroy']);

        // Rooms
        Route::get('/rooms', [RoomController::class, 'index']);
        Route::get('/rooms/available', [RoomController::class, 'available']);
        Route::post('/rooms', [RoomController::class, 'store']);
        Route::get('/rooms/{id}', [RoomController::class, 'show']);
        Route::match(['put', 'post'], '/rooms/{id}', [RoomController::class, 'update']);
        Route::post('/rooms/{id}/images', [RoomController::class, 'uploadImage']);
        Route::delete('/rooms/{id}', [RoomController::class, 'destroy']);

        // Tenancies
        Route::get('/tenancies', [TenancyController::class, 'index']);
        Route::post('/tenancies', [TenancyController::class, 'store']);
        Route::get('/tenancies/{id}', [TenancyController::class, 'show']);
        Route::match(['put', 'patch'], '/tenancies/{id}', [TenancyController::class, 'update']);
        Route::post('/tenancies/{id}/checkout', [TenancyController::class, 'checkout']);
        Route::delete('/tenancies/{id}', [TenancyController::class, 'destroy']);

        // Contracts Management
        Route::post('/tenancies/{id}/contract', [ContractController::class, 'generate']);
        Route::get('/tenancies/{id}/contract', [ContractController::class, 'show']);

        // Invoices
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::post('/invoices', [InvoiceController::class, 'store']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        Route::put('/invoices/{id}', [InvoiceController::class, 'update']);
        Route::patch('/invoices/{id}/status', [InvoiceController::class, 'updateStatus']);
        Route::delete('/invoices/{id}', [InvoiceController::class, 'destroy']);
        Route::post('/invoices/{id}/payment-promises', [PaymentPromiseController::class, 'store']);

        // Payment Promises (Janji Bayar)
        Route::get('/payment-promises', [PaymentPromiseController::class, 'index']);
        Route::patch('/payment-promises/{id}/status', [PaymentPromiseController::class, 'updateStatus']);
        Route::delete('/payment-promises/{id}', [PaymentPromiseController::class, 'destroy']);

        // Payments Management & Verification
        Route::get('/payments', [AdminPaymentController::class, 'index']);
        Route::post('/payments', [AdminPaymentController::class, 'store']);
        Route::get('/payments/export', [AdminPaymentController::class, 'export']);
        Route::get('/payments/{id}', [AdminPaymentController::class, 'show'])->whereUuid('id');
        Route::patch('/payments/{id}/verify', [AdminPaymentController::class, 'verify'])->whereUuid('id');

        // Bookings
        Route::get('/bookings', [BookingApprovalController::class, 'index']);
        Route::get('/bookings/{id}', [BookingApprovalController::class, 'show']);
        Route::post('/bookings/{id}/negotiate', [BookingApprovalController::class, 'negotiate']);
        Route::patch('/bookings/{id}/approve', [BookingApprovalController::class, 'approve']);
        Route::patch('/bookings/{id}/reject', [BookingApprovalController::class, 'reject']);
        Route::delete('/bookings/{id}', [BookingApprovalController::class, 'destroy']);

        // Complaints Management (Tenants)
        Route::get('/complaints', [AdminComplaintController::class, 'index']);
        Route::get('/complaints/{id}', [AdminComplaintController::class, 'show']);
        Route::patch('/complaints/{id}', [AdminComplaintController::class, 'update']);

        // Public Complaints Management (Guests / Public)
        Route::get('/public-complaints', [AdminPublicComplaintController::class, 'index']);
        Route::get('/public-complaints/{id}', [AdminPublicComplaintController::class, 'show']);
        Route::patch('/public-complaints/{id}', [AdminPublicComplaintController::class, 'update']);

        // Financial Reports
        Route::get('/reports/income', [ReportController::class, 'income']);
        Route::get('/reports/properties', [ReportController::class, 'properties']);
        Route::get('/reports/owners', [ReportController::class, 'owners']);
        Route::get('/reports/uncollected', [ReportController::class, 'uncollected']);
        Route::get('/reports/collected', [ReportController::class, 'collected']);
        Route::get('/reports/export', [ReportController::class, 'export']);

        // Web Portal CMS & Site Settings
        Route::get('/site-settings', [SiteSettingController::class, 'index']);
        Route::put('/site-settings', [SiteSettingController::class, 'update']);
        Route::post('/site-settings/images/{key}', [SiteSettingController::class, 'uploadImage'])
            ->whereIn('key', ['site_logo', 'hero_image']);
        Route::delete('/site-settings/images/{key}', [SiteSettingController::class, 'deleteImage'])
            ->whereIn('key', ['site_logo', 'hero_image']);

        // User Management (Pengaturan User)
        Route::get('/users', [UserManagementController::class, 'index']);
        Route::post('/users', [UserManagementController::class, 'store']);
        Route::get('/users/{id}', [UserManagementController::class, 'show'])->whereUuid('id');
        Route::put('/users/{id}', [UserManagementController::class, 'update'])->whereUuid('id');
        Route::delete('/users/{id}', [UserManagementController::class, 'destroy'])->whereUuid('id');

        // Billing & Penagihan Semi-Manual
        Route::prefix('billing')->group(function () {
            Route::get('/summary', [BillingController::class, 'summary']);
            Route::get('/targets', [BillingController::class, 'targets']);
            Route::post('/generate-link', [BillingController::class, 'generateLink']);
            Route::post('/bulk-links', [BillingController::class, 'bulkGenerateLinks']);
            Route::post('/log', [BillingController::class, 'log']);
            Route::get('/history', [BillingController::class, 'history']);

            Route::get('/templates', [BillingTemplateController::class, 'index']);
            Route::post('/templates', [BillingTemplateController::class, 'store']);
            Route::put('/templates/{id}', [BillingTemplateController::class, 'update']);
            Route::delete('/templates/{id}', [BillingTemplateController::class, 'destroy']);
            Route::post('/templates/preview', [BillingTemplateController::class, 'preview']);
        });

    });

});

