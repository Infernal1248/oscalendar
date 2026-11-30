<?php

namespace App\Http\Controllers;

use App\Models\CalendarFeed;
use App\Models\FlightSegment;
use App\Models\PersonalEvent;
use App\Models\RosterItem;
use App\Services\AirportDirectory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Response;

class CalendarFeedController extends Controller
{
    public function __construct(private AirportDirectory $airports)
    {
    }

    public function show(string $token): Response
    {
        $feed = CalendarFeed::query()
            ->where('token', $token)
            ->where('is_active', true)
            ->firstOrFail();

        abort_unless($feed->user?->hasFullAccess(), 403, 'Календарь доступен в полной версии. Проверьте подписку в личном кабинете.');

        $calendar = $this->calendar($feed);

        $feed->forceFill([
            'last_accessed_at' => now(),
            'last_generated_at' => now(),
        ])->save();

        Log::info('Calendar feed generated', [
            'feed_id' => $feed->id,
            'user_id' => $feed->user_id,
            'events_count' => $calendar['events_count'],
        ]);

        return response($calendar['content'], 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="oscalendar.ics"',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    private function calendar(CalendarFeed $feed): array
    {
        $events = [];

        foreach ($this->flightSegments($feed) as $segment) {
            $events[] = $this->flightSegmentEvent($segment, $feed);
        }

        foreach ($this->rosterItems($feed) as $item) {
            $events[] = $this->rosterItemEvent($item);
        }

        foreach (PersonalEvent::where('user_id', $feed->user_id)->orderBy('starts_at')->orderBy('id')->get() as $personal) {
            $events[] = $this->event([
                'uid' => 'personal-event-'.$personal->id.'@oscalendar',
                'summary' => $personal->title,
                'description' => $personal->description,
                'location' => $personal->location,
                'starts_at' => $personal->starts_at,
                'ends_at' => $personal->ends_at,
                'updated_at' => $personal->updated_at,
            ]);
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//oscalendar//Laravel//RU',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:oscalendar',
            'X-WR-TIMEZONE:UTC',
        ];

        foreach ($events as $event) {
            $lines = array_merge($lines, $event);
        }

        $lines[] = 'END:VCALENDAR';
        $lines[] = '';

        return [
            'content' => implode("\r\n", array_map([$this, 'foldLine'], $lines)),
            'events_count' => count($events),
        ];
    }

    private function flightSegments(CalendarFeed $feed)
    {
        return FlightSegment::query()
            ->where('user_id', $feed->user_id)
            ->withActualRosterItem()
            ->whereBetween('starts_at', [now()->subMonths(2), now()->addMonths(12)])
            ->with([
                'rosterItem',
                'crewMembers',
                'deferredItems',
            ])
            ->orderBy('starts_at')
            ->get();
    }

    private function rosterItems(CalendarFeed $feed)
    {
        return RosterItem::query()
            ->where('user_id', $feed->user_id)
            ->where('is_actual', true)
            ->where('is_removed_from_source', false)
            ->whereBetween('starts_at', [now()->subMonths(2), now()->addMonths(12)])
            ->whereDoesntHave('flightSegments')
            ->orderBy('starts_at')
            ->get();
    }

    private function flightSegmentEvent(FlightSegment $segment, CalendarFeed $feed): array
    {
        $summary = trim(implode(' ', array_filter([
            $segment->flight_number,
            $this->airports->formatRoute($segment->route_raw, compact: true),
        ])));

        $description = array_filter([
            $segment->board ? 'Борт: '.$segment->board : null,
        ]);

        if ($segment->crewMembers->isNotEmpty()) {
            if ($description !== []) {
                $description[] = '';
            }
            $description[] = 'Экипаж:';
            foreach ($segment->crewMembers->values() as $index => $crew) {
                $description[] = ($index + 1).') '.trim(($crew->role ? $crew->role.' ' : '').$crew->full_name);

                foreach ($crew->phones ?? [] as $phone) {
                    $description[] = $phone;
                }
            }
        }

        if ($feed->include_deferred && $segment->deferredItems->isNotEmpty()) {
            $description[] = '';
            $description[] = 'Неисправности:';
            foreach ($segment->deferredItems as $item) {
                $description[] = trim(($item->is_warning ? '!!! ' : '').($item->title ?: $item->group_name));
            }
        }

        return $this->event([
            'uid' => 'flight-segment-'.$segment->id.'@oscalendar',
            'summary' => $summary ?: 'Рейс',
            'description' => implode("\n", $description),
            'location' => $this->airports->formatRoute($segment->route_raw, compact: false),
            'starts_at' => $segment->starts_at,
            'ends_at' => $segment->ends_at ?: Carbon::parse($segment->starts_at)->addHours(2),
            'url' => $segment->open_doc_url ?: $segment->download_doc_url,
            'updated_at' => $segment->updated_at,
        ]);
    }

    private function rosterItemEvent(RosterItem $item): array
    {
        $isFlight = $item->kind === 'flight_ring';
        $route = $isFlight ? $this->airports->formatRoute($item->route_raw, compact: false) : $item->route_raw;
        $summary = $isFlight
            ? trim(implode(' ', array_filter([$item->flight_numbers_raw, $this->airports->formatRoute($item->route_raw, compact: true)])))
            : trim((string) $item->flight_numbers_raw);

        return $this->event([
            'uid' => 'roster-item-'.$item->id.'@oscalendar',
            'all_day' => $item->kind !== 'flight_ring' && $item->ends_at
                && ($item->source_payload['all_day'] ?? false) === true,
            'summary' => $summary ?: ($item->title ?: $item->kind ?: 'План'),
            'description' => implode("\n", array_filter([
                $route ? 'Маршрут: '.$route : null,
                $item->aircraft_type_raw ? 'Тип ВС: '.$item->aircraft_type_raw : null,
                $item->boards_raw ? 'Борт: '.$item->boards_raw : null,
            ])),
            'location' => $route,
            'starts_at' => $item->starts_at,
            'ends_at' => $item->ends_at ?: Carbon::parse($item->starts_at)->addHours(2),
            'updated_at' => $item->updated_at,
        ]);
    }

    private function event(array $data): array
    {
        $lines = [
            'BEGIN:VEVENT',
            'UID:'.$this->escape($data['uid']),
            'DTSTAMP:'.$this->icsDate(now()),
            ! empty($data['all_day'])
                ? 'DTSTART;VALUE=DATE:'.Carbon::parse($data['starts_at'])->utc()->format('Ymd')
                : 'DTSTART:'.$this->icsDate($data['starts_at']),
            ! empty($data['all_day'])
                ? 'DTEND;VALUE=DATE:'.Carbon::parse($data['ends_at'])->utc()->format('Ymd')
                : 'DTEND:'.$this->icsDate($data['ends_at']),
            'SUMMARY:'.$this->escape($data['summary']),
        ];

        if (! empty($data['description'])) {
            $lines[] = 'DESCRIPTION:'.$this->escape($data['description']);
        }

        if (! empty($data['location'])) {
            $lines[] = 'LOCATION:'.$this->escape($data['location']);
        }

        if (! empty($data['url'])) {
            $lines[] = 'URL:'.$this->escape($data['url']);
        }

        if (! empty($data['updated_at'])) {
            $lines[] = 'LAST-MODIFIED:'.$this->icsDate($data['updated_at']);
        }

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    private function icsDate($value): string
    {
        return Carbon::parse($value)->utc()->format('Ymd\THis\Z');
    }

    private function escape(?string $value): string
    {
        $value = (string) $value;
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace(';', '\;', $value);
        $value = str_replace(',', '\,', $value);
        $value = str_replace(["\r\n", "\r", "\n"], '\n', $value);

        return $value;
    }

    private function foldLine(string $line): string
    {
        $result = '';

        while (mb_strlen($line) > 75) {
            $result .= mb_substr($line, 0, 75)."\r\n ";
            $line = mb_substr($line, 75);
        }

        return $result.$line;
    }
}
