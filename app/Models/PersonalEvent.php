<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PersonalEvent extends Model
{
    protected $fillable = ['user_id', 'title', 'starts_at', 'ends_at', 'description', 'location'];

    protected $casts = ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];

    public function workplanItem(): array
    {
        return [
            'id' => 'personal-'.$this->id,
            'personal_event_id' => $this->id,
            'kind' => 'personal_event',
            'all_day' => false,
            'title' => $this->title,
            'flight_numbers_raw' => null,
            'route_raw' => null,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'updated_at' => $this->updated_at,
            'description' => $this->description,
            'location' => $this->location,
            'segments' => [],
        ];
    }
}
