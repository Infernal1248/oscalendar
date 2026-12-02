<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class FlightDeferredItem extends Model
{
    public const GROUP_TITLES = [
        'mel' => 'DEFERRED ITEMS ACCORDING MEL/CDL',
        'nef' => 'DEFERRED ITEMS ACCORDING NEF',
        'defects' => 'OTHER DEFERRED DEFECTS',
    ];

    protected $fillable = [
        'flight_segment_id',
        'group_name',
        'title',
        'ata',
        'work_order',
        'issued_at',
        'due_at',
        'mel',
        'tah',
        'tac',
        'is_warning',
        'raw_data',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'due_at' => 'datetime',
        'is_warning' => 'boolean',
        'raw_data' => 'array',
    ];

    public function flightSegment(): BelongsTo
    {
        return $this->belongsTo(FlightSegment::class);
    }

    public function groupKey(): ?string
    {
        $name = Str::upper(Str::squish((string) $this->group_name));
        $name = preg_replace('~\s*/\s*~u', '/', $name);

        return match ($name) {
            'DEFERRED ITEMS ACCORDING MEL', self::GROUP_TITLES['mel'] => 'mel',
            self::GROUP_TITLES['nef'] => 'nef',
            'DEFERRED DEFECTS', self::GROUP_TITLES['defects'] => 'defects',
            default => null,
        };
    }
}
