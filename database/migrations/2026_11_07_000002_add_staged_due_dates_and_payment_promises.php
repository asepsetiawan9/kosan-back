<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('invoices', 'due_date_2')) {
                $table->date('due_date_2')->nullable()->after('due_date');
            }
            if (!Schema::hasColumn('invoices', 'due_date_3')) {
                $table->date('due_date_3')->nullable()->after('due_date_2');
            }
        });

        Schema::dropIfExists('payment_promises');

        Schema::create('payment_promises', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignUuid('tenancy_id')->constrained('tenancies')->cascadeOnDelete();
            $table->date('promised_date')->index();
            $table->decimal('promised_amount', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('aktif')->index(); // aktif, ditepati, diingkari
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_promises');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['due_date_2', 'due_date_3']);
        });
    }
};

