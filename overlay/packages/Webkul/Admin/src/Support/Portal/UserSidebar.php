<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Each user's own sidebar: the order of the main items and the ones they hid
 * (table txn_user_sidebar, page "Customize sidebar", SidebarController).
 *
 * Only the sidebar changes: a hidden item's page still opens and nobody loses
 * a permission. Settings can't be hidden (the way back to this page). Sub-items
 * (Mail > Inbox ...) keep their order. An item added to Krayin later shows in
 * its standard place until the user moves it.
 *
 * Applied by Http\Middleware\ApplyUserSidebar, which rewrites config('menu.admin')
 * for the request before Krayin draws the sidebar.
 */
final class UserSidebar
{
    public const ALWAYS_SHOWN = ['settings'];

    /**
     * The main items (no sub-items), in the standard order, that this user's role may see. From the
     * standard menu (ApplyUserSidebar keeps it), so items the user hid are still listed.
     */
    public static function items(): array
    {
        return collect(config('menu.admin_standard', config('menu.admin', [])))
            ->filter(fn ($item) => isset($item['key']) && ! str_contains($item['key'], '.'))
            ->filter(fn ($item) => bouncer()->hasPermission($item['key']))
            ->sortBy(fn ($item) => (float) ($item['sort'] ?? 0))
            ->map(fn ($item) => [
                'key' => $item['key'],
                'name' => self::label((string) ($item['name'] ?? $item['key'])),
                'icon' => (string) ($item['icon-class'] ?? ''),
                'locked' => in_array($item['key'], self::ALWAYS_SHOWN, true),
            ])
            ->values()
            ->all();
    }

    /** ['order' => [...keys], 'hidden' => [...keys]]; empty when the user never changed it. */
    public static function prefs(int $userId): array
    {
        try {
            $row = DB::table('txn_user_sidebar')->where('user_id', $userId)->first();
        } catch (Throwable) {
            $row = null; // table not migrated yet: the standard sidebar
        }

        return [
            'order' => $row ? array_values(array_filter((array) json_decode((string) $row->item_order, true), 'is_string')) : [],
            'hidden' => $row ? array_values(array_filter((array) json_decode((string) $row->hidden, true), 'is_string')) : [],
        ];
    }

    public static function save(int $userId, array $order, array $hidden): void
    {
        $hidden = array_values(array_diff(array_unique($hidden), self::ALWAYS_SHOWN));

        DB::table('txn_user_sidebar')->updateOrInsert(
            ['user_id' => $userId],
            ['item_order' => json_encode(array_values(array_unique($order))), 'hidden' => json_encode($hidden), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    public static function reset(int $userId): void
    {
        DB::table('txn_user_sidebar')->where('user_id', $userId)->delete();
    }

    /**
     * The menu config with the user's order and hidden items applied. Main items take the
     * places the user gave them; an item the user never placed (new in Krayin) keeps its
     * standard slot. Hidden items are removed with their sub-items.
     */
    public static function apply(array $menu, array $prefs): array
    {
        if (! $prefs['order'] && ! $prefs['hidden']) {
            return $menu;
        }

        $top = collect($menu)
            ->filter(fn ($item) => isset($item['key']) && ! str_contains($item['key'], '.'))
            ->sortBy(fn ($item) => (float) ($item['sort'] ?? 0))
            ->pluck('key')
            ->values()
            ->all();

        // The slots of the items the user placed are refilled in the user's order.
        $placed = array_values(array_filter($prefs['order'], fn ($key) => in_array($key, $top, true)));
        $queue = $placed;
        $final = [];

        foreach ($top as $key) {
            $final[] = in_array($key, $placed, true) ? array_shift($queue) : $key;
        }

        $position = array_flip($final);

        $hidden = array_diff($prefs['hidden'], self::ALWAYS_SHOWN);

        return array_values(array_filter(array_map(function ($item) use ($position) {
            $key = (string) ($item['key'] ?? '');

            if ($key !== '' && ! str_contains($key, '.') && isset($position[$key])) {
                $item['sort'] = $position[$key] + 1;
            }

            return $item;
        }, $menu), function ($item) use ($hidden) {
            $root = explode('.', (string) ($item['key'] ?? ''))[0];

            return ! in_array($root, $hidden, true);
        }));
    }

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('txn_user_sidebar');
        } catch (Throwable) {
            return false;
        }
    }

    private static function label(string $name): string
    {
        $text = trans($name);

        return is_string($text) ? $text : $name;
    }
}
