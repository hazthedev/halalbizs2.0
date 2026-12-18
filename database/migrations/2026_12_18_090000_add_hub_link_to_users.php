<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Muslim Hub partner link (docs/API.md "Partner: Muslim Hub"). `hub_user_id`
 * is the Hub user's public id for an account linked server to server (unique,
 * cleared on unlink); `source` marks an account the Hub created ('muslim_hub'),
 * NULL for every account that signed up on HalalBizs. No backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('hub_user_id', 64)->nullable()->unique();
            $table->string('source', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['hub_user_id']);
            $table->dropColumn(['hub_user_id', 'source']);
        });
    }
};
