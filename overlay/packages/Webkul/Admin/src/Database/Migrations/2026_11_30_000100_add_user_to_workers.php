<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The Krayin login of a worker (My work portal). One login per worker;
 * deleting the user leaves the worker without a login.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('workers', 'user_id')) {
            return;
        }

        // Krayin's users.id is an unsigned int (increments); match it.
        $type = DB::selectOne(
            "select DATA_TYPE as t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = 'users' and COLUMN_NAME = 'id'"
        )?->t;

        Schema::table('workers', function (Blueprint $table) use ($type) {
            $column = $type === 'bigint'
                ? $table->unsignedBigInteger('user_id')
                : $table->unsignedInteger('user_id');
            $column->nullable()->unique()->after('email');

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('workers', 'user_id')) {
            return;
        }

        Schema::table('workers', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
