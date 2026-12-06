<?php

namespace Webkul\Admin\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ActivityResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id ?? null,
            'title' => $this->title,
            'type' => $this->type,
            'comment' => $this->comment,
            'additional' => is_array($this->resource->additional) ? $this->resource->additional : json_decode($this->resource->additional, true),
            'schedule_from' => $this->schedule_from,
            'schedule_to' => $this->schedule_to,
            'is_done' => $this->is_done,
            'user' => new UserResource($this->user),
            'files' => ActivityFileResource::collection($this->files),
            'participants' => ActivityParticipantResource::collection($this->participants),
            // Emails in a lead's activity list come as plain objects (Krayin's
            // Lead ActivityController) without workers or location: empty for them.
            'workers' => collect($this->resource instanceof \Illuminate\Database\Eloquent\Model ? $this->resource->workers : ($this->resource->workers ?? []))
                ->map(fn ($worker) => [
                    'id' => $worker->id,
                    'name' => $worker->name,
                    'color' => $worker->calendar_color,
                ])->values(),
            'location' => $this->resource->location ?? null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
