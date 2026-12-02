<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FlightSegment extends Model
{
    protected $fillable = [
        'user_id',
        'roster_item_id',
        'source',
        'source_para_id',
        'source_segment_id',
        'flight_number',
        'route_raw',
        'departure_name',
        'arrival_name',
        'aircraft_type',
        'board',
        'purpose',
        'starts_at',
        'ends_at',
        'parking_minutes',
        'dep_stand',
        'arr_stand',
        'open_doc_url',
        'download_doc_url',
        'ofp_url',
        'next_update_at',
        'source_hash',
        'source_payload',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'next_update_at' => 'datetime',
        'parking_minutes' => 'integer',
        'source_payload' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rosterItem(): BelongsTo
    {
        return $this->belongsTo(RosterItem::class);
    }

    public function crewMembers(): HasMany
    {
        return $this->hasMany(FlightCrewMember::class);
    }

    public function deferredItems(): HasMany
    {
        return $this->hasMany(FlightDeferredItem::class);
    }

    public function sortedDeferredItems(): Collection
    {
        return $this->deferredItems->sort(function (FlightDeferredItem $left, FlightDeferredItem $right): int {
            $byIssueDate = ($left->issued_at?->getTimestamp() ?? PHP_INT_MAX)
                <=> ($right->issued_at?->getTimestamp() ?? PHP_INT_MAX);
            if ($byIssueDate !== 0) {
                return $byIssueDate;
            }

            $leftOrder = trim((string) $left->work_order);
            $rightOrder = trim((string) $right->work_order);

            return (($leftOrder === '') <=> ($rightOrder === ''))
                ?: strnatcasecmp($leftOrder, $rightOrder)
                ?: ($left->id <=> $right->id);
        })->values();
    }

    public function scopeWithActualRosterItem($query)
    {
        return $query->whereHas('rosterItem', function ($query) {
            $query->where('is_actual', true)
                ->where('is_removed_from_source', false);
        });
    }
}
