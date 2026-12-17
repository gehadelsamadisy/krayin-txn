<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webkul\Admin\Models\Worker;

/**
 * Files on a lead, any type (table txn_lead_files, local disk, never public).
 *
 *   office   adds and deletes files on the lead page ("Files" card,
 *            Lead\LeadFilesController; permissions leads.view / leads.edit).
 *   worker   adds files on their visit page (My work); a file keeps its visit
 *            and the visit's lead. A worker sees the files of their own visits
 *            and of those visits' leads, and deletes only their own.
 *
 * Every file is served through a Krayin route that checks who is asking.
 * Only JPG, PNG, WebP, GIF and PDF open in the browser; everything else is
 * downloaded (so an HTML or SVG file can never run as a page of Krayin).
 *
 * Limits: config/automation.php visits.photo_max_mb (per file) and
 * visits.photo_max_count (per lead, or per visit without a lead); Settings >
 * TXN Settings > Automation > Field visits. The server's own PHP upload limit
 * also applies (serverMaxMb).
 */
final class LeadFiles
{
    public const DIR = 'txn/lead-files';

    /** Shown as pictures (thumbnails). */
    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Opened in the browser; every other type is a download. */
    public const INLINE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

    /** All files of a lead: added on the lead page or on any of its visits. Newest first. */
    public static function forLead(int $leadId): Collection
    {
        return DB::table('txn_lead_files')
            ->where(fn ($query) => $query
                ->where('lead_id', $leadId)
                ->orWhereIn('activity_id', DB::table('lead_activities')->where('lead_id', $leadId)->select('activity_id')))
            ->orderByDesc('id')
            ->get();
    }

    /** A visit's files plus its lead's files (what the worker sees on the visit page). Newest first. */
    public static function forVisit(int $activityId): Collection
    {
        $leadId = self::leadOf($activityId);

        return $leadId
            ? self::forLead($leadId)
            : DB::table('txn_lead_files')->where('activity_id', $activityId)->orderByDesc('id')->get();
    }

    /** Only the files added on this visit (the appointment page). */
    public static function ofVisit(int $activityId): Collection
    {
        return DB::table('txn_lead_files')->where('activity_id', $activityId)->orderBy('id')->get();
    }

    public static function leadOf(int $activityId): ?int
    {
        $id = DB::table('lead_activities')->where('activity_id', $activityId)->value('lead_id');

        return $id ? (int) $id : null;
    }

    public static function find(int $id): ?object
    {
        return DB::table('txn_lead_files')->find($id);
    }

    public static function maxMb(): int
    {
        return max(1, min((int) config('automation.visits.photo_max_mb', 25), self::serverMaxMb()));
    }

    public static function maxCount(): int
    {
        return max(1, (int) config('automation.visits.photo_max_count', 50));
    }

    /** What PHP accepts for one file (upload_max_filesize, post_max_size), in MB. */
    public static function serverMaxMb(): int
    {
        $bytes = array_filter([self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')]);

        return $bytes ? max(1, intdiv(min($bytes), 1024 * 1024)) : 1024;
    }

    /** How many more files fit: per lead, or per visit when the visit has no lead. */
    public static function left(?int $leadId, ?int $activityId = null): int
    {
        $count = $leadId ? self::forLead($leadId)->count() : DB::table('txn_lead_files')->where('activity_id', $activityId)->count();

        return max(0, self::maxCount() - $count);
    }

    /** Validation rules and messages for an upload field "files" (any type). */
    public static function rules(int $left): array
    {
        $maxMb = self::maxMb();

        return [[
            'files' => ['required', 'array', 'max:'.$left],
            'files.*' => ['file', 'max:'.($maxMb * 1024)],
        ], [
            'files.required' => 'Choose at least one file.',
            'files.max' => "You can add {$left} more ".($left === 1 ? 'file' : 'files').'.',
            'files.*.max' => "Each file can be at most {$maxMb} MB.",
            'files.*.file' => "A file could not be uploaded. It may be larger than {$maxMb} MB; try again.",
        ]];
    }

    /** Saves one uploaded file. Returns the new row id. */
    public static function store(UploadedFile $file, ?int $leadId, ?int $activityId, ?Worker $worker, $user): int
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());
        $extension = preg_match('/^[a-z0-9]{1,10}$/', $extension) ? $extension : 'bin';
        $folder = self::DIR.'/'.($leadId ? 'lead-'.$leadId : 'visit-'.$activityId);
        $path = $file->storeAs($folder, Str::uuid()->toString().'.'.$extension, 'local');

        return (int) DB::table('txn_lead_files')->insertGetId([
            'lead_id' => $leadId,
            'activity_id' => $activityId,
            'worker_id' => $worker?->id,
            'user_id' => $user->id ?? null,
            'uploaded_by' => mb_substr($worker?->name ?? (string) ($user->name ?? 'Office'), 0, 120),
            'path' => $path,
            'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'mime' => mb_substr((string) ($file->getMimeType() ?: 'application/octet-stream'), 0, 120),
            'size' => (int) $file->getSize(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Removes the row and the file on disk. */
    public static function delete(object $file): void
    {
        Storage::disk('local')->delete($file->path);
        DB::table('txn_lead_files')->where('id', $file->id)->delete();
    }

    /** A worker may open a file of their own visit, or of a lead one of their visits belongs to. */
    public static function workerCanSee(Worker $worker, object $file): bool
    {
        $visits = $worker->assignedActivities()->select('activities.id');

        if ($file->activity_id && (clone $visits)->whereKey($file->activity_id)->exists()) {
            return true;
        }

        $leadId = $file->lead_id ?: ($file->activity_id ? self::leadOf((int) $file->activity_id) : null);

        return $leadId && DB::table('lead_activities')->where('lead_id', $leadId)->whereIn('activity_id', $visits)->exists();
    }

    /** A worker deletes only what they added themselves. */
    public static function workerCanDelete(Worker $worker, object $file): bool
    {
        return (int) $file->worker_id === (int) $worker->id && self::workerCanSee($worker, $file);
    }

    /** The file response: JPG/PNG/WebP/GIF/PDF open in the browser, everything else downloads. */
    public static function response(object $file)
    {
        $disk = Storage::disk('local');

        abort_unless($disk->exists($file->path), 404, 'The file is missing.');

        $inline = in_array($file->mime, self::INLINE_MIMES, true);
        $headers = [
            'Content-Type' => $inline ? $file->mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($file->mime !== 'application/pdf') {
            // Nothing in a file may run as part of Krayin (the PDF viewer needs scripts, the rest doesn't).
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        return $disk->response($file->path, self::name($file), $headers, $inline ? 'inline' : 'attachment');
    }

    public static function name(object $file): string
    {
        return $file->original_name ?: basename($file->path);
    }

    public static function isImage(object $file): bool
    {
        return in_array($file->mime, self::IMAGE_MIMES, true);
    }

    /** "PDF", "DOCX", ... for the file tile. */
    public static function kind(object $file): string
    {
        return strtoupper(pathinfo(self::name($file), PATHINFO_EXTENSION) ?: pathinfo($file->path, PATHINFO_EXTENSION)) ?: 'FILE';
    }

    public static function size(object $file): string
    {
        $bytes = (int) $file->size;

        return match (true) {
            $bytes >= 1024 * 1024 => round($bytes / 1024 / 1024, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }

    private static function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));

        if ($value === '' || $value === '0' || $value === '-1') {
            return 0;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
