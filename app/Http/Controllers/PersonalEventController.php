<?php

namespace App\Http\Controllers;

use App\Models\PersonalEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class PersonalEventController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('workplan.view'), 403);
        $event = PersonalEvent::create($this->attributes($request) + ['user_id' => $request->user()->id]);

        return response()->json($event->workplanItem(), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $event = $this->ownedEvent($request, $id);
        $event->update($this->attributes($request, $event));

        return response()->json($event->workplanItem());
    }

    public function destroy(Request $request, int $id): Response
    {
        $this->ownedEvent($request, $id)->delete();

        return response()->noContent();
    }

    private function ownedEvent(Request $request, int $id): PersonalEvent
    {
        abort_unless($request->user()->hasPermission('workplan.view'), 403);

        return PersonalEvent::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function attributes(Request $request, ?PersonalEvent $event = null): array
    {
        $format = 'Y-m-d\TH:i';
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'starts_at' => ['required', 'date_format:'.$format],
            'ends_at' => ['required', 'date_format:'.$format],
            'timezone' => ['required', 'timezone'],
            'description' => ['nullable', 'string', 'max:4000'],
            'location' => ['nullable', 'string', 'max:255'],
        ], [
            'title.required' => 'Укажите название события.',
            'starts_at.required' => 'Укажите дату и время начала.',
            'ends_at.required' => 'Укажите дату и время окончания.',
        ]);
        $timezone = $data['timezone'];
        unset($data['timezone']);

        foreach (['starts_at', 'ends_at'] as $field) {
            $local = $data[$field];
            $previous = $event?->{$field};
            $time = $previous?->setTimezone($timezone)->format($format) === $local
                ? $previous
                : CarbonImmutable::createFromFormat('!'.$format, $local, $timezone);
            if ($time->setTimezone($timezone)->format($format) !== $local) {
                throw ValidationException::withMessages([$field => 'Выбранного времени нет в указанном часовом поясе.']);
            }
            $data[$field] = $time->utc();
        }

        if ($data['ends_at']->lte($data['starts_at'])) {
            throw ValidationException::withMessages(['ends_at' => 'Окончание должно быть позже начала.']);
        }

        return $data;
    }
}
