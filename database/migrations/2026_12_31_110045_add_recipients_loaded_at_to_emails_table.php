<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Marks when a send run stopped loading recipients. Send jobs no longer
     * belong to the campaign batch, so the batch finishing only means loading
     * ended; the send closes once this is set and no delivery is in flight.
     * It is null while a send or resume is still loading.
     */
    public function up(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->timestamp('recipients_loaded_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->dropColumn('recipients_loaded_at');
        });
    }
};
