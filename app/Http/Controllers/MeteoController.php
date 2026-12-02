<?php

namespace App\Http\Controllers;

use App\Services\AirportDirectory;
use App\Services\MeteoReports;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MeteoController extends Controller
{
    private const RECENT_LIMIT = 10;

    public function __construct(
        private AirportDirectory $airports,
        private MeteoReports $meteo,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $saved = $this->savedRequest($this->activeUserId($request))->first();

        return $this->snapshotResponse(['request' => $saved === null ? null : $this->snapshot($saved)]);
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $this->activeUserId($request);
        $input = $request->validate(['airports' => ['required', 'string', 'max:400']])['airports'];

        return $this->fetchAndSave($userId, $input);
    }

    public function refresh(Request $request): JsonResponse
    {
        $userId = $this->activeUserId($request);
        $saved = $this->savedRequest($userId)->first();
        abort_if($saved === null, 404, 'Сохранённого запроса погоды пока нет.');
        $input = $request->validate(['displayed_airports' => ['sometimes', 'required', 'string', 'max:400']]);

        return $this->fetchAndSave($userId, $input['displayed_airports'] ?? $saved->airports, $saved);
    }

    public function lists(Request $request): JsonResponse
    {
        $userId = $this->activeUserId($request);
        $saved = $this->savedRequest($userId)->first();

        return $this->snapshotResponse([
            'templates' => DB::table('meteo_templates')->where('user_id', $userId)
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'airports']),
            'recent' => array_column($this->recentLists($saved), 'airports'),
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $userId = $this->activeUserId($request);
        $values = $this->templateInput($request);
        $id = DB::table('meteo_templates')->insertGetId($values + ['user_id' => $userId]);

        return $this->snapshotResponse(['id' => $id] + $values, 201);
    }

    public function updateTemplate(Request $request, int $id): JsonResponse
    {
        $template = DB::table('meteo_templates')->where('user_id', $this->activeUserId($request))->where('id', $id);
        $values = $this->templateInput($request);
        abort_if($template->update($values) === 0 && ! $template->exists(), 404);

        return $this->snapshotResponse(['id' => $id] + $values);
    }

    public function destroyTemplate(Request $request, int $id): Response
    {
        $deleted = DB::table('meteo_templates')->where('user_id', $this->activeUserId($request))->where('id', $id)->delete();
        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    private function templateInput(Request $request): array
    {
        $values = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'airports' => ['required', 'string', 'max:400'],
        ]);
        $this->airportNames($values['airports']);

        return $values;
    }

    private function activeUserId(Request $request): int
    {
        abort_unless($request->user()->status === 'active', 403);

        return $request->user()->id;
    }

    private function savedRequest(int $userId): Builder
    {
        return DB::table('meteo_last_requests')->where('user_id', $userId);
    }

    private function snapshot(object $saved): array
    {
        return [
            'airports' => $saved->airports,
            'results' => json_decode($saved->results, true, 512, JSON_THROW_ON_ERROR),
            'received_at' => Carbon::parse($saved->received_at, 'UTC')->toIso8601String(),
        ];
    }

    private function snapshotResponse(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function fetchAndSave(int $userId, string $airports, ?object $previous = null): JsonResponse
    {
        $results = $this->fetchReports($airports);
        $receivedAt = now('UTC');
        $saved = in_array('ok', array_column($results, 'status'), true);

        if ($saved) {
            $superseded = DB::transaction(function () use ($userId, $airports, $results, $receivedAt, $previous) {
                // Serialize history updates even when this account is saving its first request.
                DB::table('users')->where('id', $userId)->lockForUpdate()->firstOrFail(['id']);
                $query = $this->savedRequest($userId);
                $current = (clone $query)->lockForUpdate()->first();
                if ($previous !== null) {
                    abort_if($current === null, 404, 'Сохранённого запроса погоды пока нет.');
                    if ($previous->airports !== $current->airports || $previous->received_at !== $current->received_at) {
                        return $current;
                    }
                }

                $entry = $this->historyEntry($airports, $results);
                $recent = array_filter($this->recentLists($current), fn ($old) => $old['stations'] !== $entry['stations']);
                $query->upsert([
                    'user_id' => $userId,
                    'airports' => $airports,
                    'results' => json_encode($results, JSON_THROW_ON_ERROR),
                    'received_at' => $receivedAt->format('Y-m-d H:i:s.u'),
                    'recent_lists' => json_encode(array_slice([$entry, ...$recent], 0, self::RECENT_LIMIT), JSON_THROW_ON_ERROR),
                ], ['user_id']);

                return null;
            }, 3);
            if ($superseded !== null) {
                return $this->snapshotResponse($this->snapshot($superseded) + ['saved' => true]);
            }
        }

        return $this->snapshotResponse([
            'airports' => $airports,
            'received_at' => $receivedAt->toIso8601String(),
            'results' => $results,
            'saved' => $saved,
        ]);
    }

    private function historyEntry(string $airports, array $results): array
    {
        $stations = array_map(fn ($station) => $station['icao'] ?? mb_strtoupper(trim($station['name'])), $results);

        return ['airports' => $airports, 'stations' => $stations];
    }

    private function recentLists(?object $saved): array
    {
        if ($saved === null) {
            return [];
        }
        if ($saved->recent_lists !== null) {
            return json_decode($saved->recent_lists, true, 512, JSON_THROW_ON_ERROR);
        }

        // A snapshot stored before request history was introduced is already a successful list.
        return [$this->historyEntry($saved->airports, json_decode($saved->results, true, 512, JSON_THROW_ON_ERROR))];
    }

    private function airportNames(string $input): array
    {
        $names = $this->airports->splitInput($input);
        if ($names === [] || count($names) > AirportDirectory::MAX_QUERY_AIRPORTS) {
            throw ValidationException::withMessages(['airports' => 'Укажите от 1 до 10 аэропортов.']);
        }

        return $names;
    }

    private function fetchReports(string $input): array
    {
        $names = $this->airportNames($input);
        $results = [];
        $codes = [];
        foreach ($names as $name) {
            $airport = $this->airports->find($name);
            $icao = $airport['icao'] ?? null;
            if ($icao !== null) {
                if (isset($codes[$icao])) {
                    continue;
                }
                $codes[$icao] = true;
            }
            $results[] = [
                'name' => $airport['name'] ?? $name,
                'icao' => $icao,
                'iata' => $airport['iata'] ?? null,
                'report' => null,
                'status' => match (true) {
                    $airport === null => 'unknown_airport',
                    $icao === null => 'missing_icao',
                    default => 'unavailable',
                },
            ];
        }

        if ($codes !== []) {
            try {
                $reports = $this->meteo->fetch(array_keys($codes));
            } catch (RuntimeException $exception) {
                abort(503, 'Метеосервис временно недоступен. Попробуйте ещё раз.');
            }

            foreach ($results as $index => $result) {
                $icao = $result['icao'];
                if ($icao !== null && isset($reports[$icao])) {
                    $results[$index]['report'] = $reports[$icao];
                    $results[$index]['status'] = 'ok';
                }
            }
        }

        return $results;
    }
}
