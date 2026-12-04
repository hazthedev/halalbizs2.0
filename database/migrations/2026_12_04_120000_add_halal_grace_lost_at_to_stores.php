<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HB-GATE2 (HB-DEC-1204a ruling 1): set when any of the store's halal
 * certificates is rejected, cleared when any is approved. While set, no
 * certificate of the store buys the 14-day review grace (ProductPublishPolicy),
 * except the renewal of one already approved. Read per row, never in a WHERE,
 * so no index. Nullable, no backfill in the migration: stores already holding
 * a rejected certificate are marked by a separate, owner-approved data step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->timestamp('halal_grace_lost_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stores', fn (Blueprint $t) => $t->dropColumn('halal_grace_lost_at'));
    }
};
