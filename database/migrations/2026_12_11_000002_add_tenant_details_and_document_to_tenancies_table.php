<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenancies', function (Blueprint $table) {
            $table->string('tenant_nik', 30)->nullable()->after('tenant_email');
            $table->date('tenant_birth_date')->nullable()->after('tenant_nik');
            $table->text('tenant_address')->nullable()->after('tenant_birth_date');
            $table->string('tenant_occupation', 100)->nullable()->after('tenant_address');
            $table->string('tenant_workplace', 255)->nullable()->after('tenant_occupation');
            $table->string('document_type', 30)->nullable()->after('tenant_workplace');
            $table->string('document_path')->nullable()->after('document_type');
            $table->string('document_original_name')->nullable()->after('document_path');
        });
    }

    public function down(): void
    {
        Schema::table('tenancies', function (Blueprint $table) {
            $table->dropColumn([
                'tenant_nik',
                'tenant_birth_date',
                'tenant_address',
                'tenant_occupation',
                'tenant_workplace',
                'document_type',
                'document_path',
                'document_original_name',
            ]);
        });
    }
};
