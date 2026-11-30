<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Role "Worker": field staff who only see My work (their own visits, day
 * route, mark done, notes). No leads, contacts or settings. Safe to run
 * again: an existing "Worker" role keeps what the admin gave it and only
 * gains the portal permissions it is missing.
 * Same keys as Support\Portal\WorkerPortal::PERMISSIONS.
 */
return new class extends Migration
{
    private const NAME = 'Worker';

    private const PERMISSIONS = ['my_work', 'my_work.visits', 'my_work.visits.update'];

    public function up(): void
    {
        $role = DB::table('roles')->where('name', self::NAME)->first();

        if (! $role) {
            DB::table('roles')->insert([
                'name' => self::NAME,
                'description' => 'Field staff: only My work (own visits, day route, mark done, notes).',
                'permission_type' => 'custom',
                'permissions' => json_encode(self::PERMISSIONS),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if ($role->permission_type !== 'custom') {
            return;
        }

        $current = json_decode((string) $role->permissions, true) ?: [];
        $merged = array_values(array_unique([...$current, ...self::PERMISSIONS]));

        if ($merged !== $current) {
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($merged), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('name', self::NAME)->first();

        if ($role && DB::table('users')->where('role_id', $role->id)->doesntExist()) {
            DB::table('roles')->where('id', $role->id)->delete();
        }
    }
};
