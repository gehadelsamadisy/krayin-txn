<?php

namespace Webkul\Admin\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Changed hours on one date. With a worker_id: that worker works exactly these
 * hours that day (even on a weekend or company holiday). Without: company
 * "special hours" that cut everyone's day to these hours (e.g. close at 1 PM).
 * See Support/Contact/WorkerAvailability.
 */
class ScheduleOverride extends Model
{
    protected $fillable = ['worker_id', 'date', 'ranges', 'note'];

    protected $casts = [
        'date' => 'date',
        'ranges' => 'array',
    ];

    public function worker()
    {
        return $this->belongsTo(Worker::class);
    }
}
