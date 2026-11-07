<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('offered_price', 12, 2)->nullable()->after('requested_move_in');
            $table->decimal('agreed_price', 12, 2)->nullable()->after('offered_price');
            $table->text('negotiation_notes')->nullable()->after('agreed_price');
        });

        Schema::create('booking_negotiations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('party', 30)->default('calon_penghuni'); // admin, calon_penghuni
            $table->decimal('offered_price', 12, 2);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_negotiations');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['offered_price', 'agreed_price', 'negotiation_notes']);
        });
    }
};

