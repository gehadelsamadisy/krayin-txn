<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Each user's own sidebar (Support\Portal\UserSidebar, Customize sidebar page):
 * the order of the main items and the ones they hid. Only the sidebar: hiding
 * an item never takes away access to its page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('txn_user_sidebar')) {
            Schema::create('txn_user_sidebar', function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
                $table->json('item_order');   // ["workers_chat", "leads", ...] main item keys, top to bottom
                $table->json('hidden');       // ["quotes", ...]
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('txn_user_sidebar');
    }
};
