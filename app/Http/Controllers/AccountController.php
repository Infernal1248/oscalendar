<?php

namespace App\Http\Controllers;

use App\Models\CalendarFeed;
use App\Models\PersonalEvent;
use App\Models\PortalCredential;
use App\Models\RosterItem;
use App\Models\FlightSegment;
use App\Models\RosterChangeEvent;
use App\Models\User;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:1000'],
        ]);

        $localUser = User::query()->where('login', $credentials['login'])->first();

        if ($localUser) {
            if ($localUser->status === 'active'
                && is_string($localUser->password)
                && Hash::check($credentials['password'], $localUser->password)) {
                return $this->authenticated($localUser);
            }

            return response()->json(['message' => 'Неверный логин или пароль.'], 422);
        }

        $portalCredentials = PortalCredential::query()
            ->with('user')
            ->where('portal', 'rossiya_edu')
            ->where('login', $credentials['login'])
            ->where('status', 'active')
            ->whereHas('user', fn ($query) => $query->where('status', 'active')->whereNull('login')->where('role', 'user'))
            ->limit(2)
            ->get();

        // Never select an arbitrary account when portal credentials are shared.
        $portalCredential = $portalCredentials->count() === 1 ? $portalCredentials->first() : null;

        if (! $portalCredential
            || ! hash_equals(Crypt::decryptString($portalCredential->password_encrypted), $credentials['password'])) {
            return response()->json(['message' => 'Неверный логин или пароль.'], 422);
        }

        return $this->authenticated($portalCredential->user);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->userData($request->user()));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        $data = $request->validate([
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
        ]);

        $request->user()->forceFill($data)->save();

        return response()->json($this->userData($request->user()));
    }

    public function photo(Request $request): JsonResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        $profile = $request->user()->portalProfile;

        return response()->json(['photo' => $profile?->photo_base64
            ? 'data:'.$profile->photo_mime.';base64,'.$profile->photo_base64 : null])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updatePortalCredentials(Request $request, \App\Services\PortalCredentialUpdater $updater): JsonResponse
    {
        abort_unless($request->user()->status === 'active', 403);
        abort_unless($request->user()->portalCredentials()->where('portal', 'rossiya_edu')->exists(), 404);
        $data = $request->validate([
            'login' => ['required', 'string', 'max:150', 'regex:/\S/u'],
            'password' => ['required', 'string', 'max:1000', 'confirmed', 'regex:/\S/u'],
        ]);
        $updater->save($request->user(), $data['login'], $data['password']);
        return response()->json($this->userData($request->user()->fresh()))->header('Cache-Control', 'private, no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        if (is_string($endpoint = $request->input('push_endpoint'))) {
            \App\Models\PushSubscription::where('user_id', $request->user()->id)
                ->where('endpoint_hash', hash('sha256', $endpoint))->delete();
        }
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $this->permit($request, 'dashboard.view');
        $items = $this->actualRoster($request);

        return response()->json([
            'upcoming_count' => (clone $items)->where('starts_at', '>=', now())->count(),
            'flights_count' => (clone $items)->where('kind', 'flight_ring')->where('starts_at', '>=', now())->count(),
            'next_item' => (clone $items)->where('starts_at', '>=', now())->orderBy('starts_at')->first(),
            'personal_events' => $request->user()->hasPermission('workplan.view')
                ? PersonalEvent::where('user_id', $request->user()->id)->where('ends_at', '>', now())
                    ->orderBy('starts_at')->orderBy('id')->limit(5)->get()->map->workplanItem()
                : [],
        ]);
    }

    public function workplan(Request $request): JsonResponse
    {
        $this->permit($request, 'workplan.view');

        $items = $this->actualRoster($request)
            ->with(['flightSegments' => fn ($query) => $query
                ->select([
                    'id', 'roster_item_id', 'flight_number', 'route_raw', 'departure_name', 'arrival_name',
                    'aircraft_type', 'board', 'starts_at', 'ends_at',
                ])
                ->orderBy('starts_at')])
            ->where('starts_at', '<=', now()->addMonths(12))
            ->orderBy('starts_at')
            ->get()
            ->map(fn (RosterItem $item) => [
                'id' => $item->id,
                'kind' => $item->kind,
                'all_day' => (bool) ($item->source_payload['all_day'] ?? false),
                'title' => $item->title,
                'flight_numbers_raw' => $item->flight_numbers_raw,
                'route_raw' => $item->route_raw,
                'starts_at' => $item->starts_at,
                'ends_at' => $item->ends_at,
                'updated_at' => $item->updated_at,
                'segments' => $item->flightSegments->map(fn (FlightSegment $segment) => [
                    'id' => $segment->id,
                    'flight_number' => $segment->flight_number,
                    'route_raw' => $segment->route_raw,
                    'departure_name' => $segment->departure_name,
                    'arrival_name' => $segment->arrival_name,
                    'aircraft_type' => $segment->aircraft_type,
                    'board' => $segment->board,
                    'starts_at' => $segment->starts_at,
                    'ends_at' => $segment->ends_at,
                ]),
            ]);

        $personalEvents = PersonalEvent::where('user_id', $request->user()->id)->orderBy('id')->get();

        return response()->json($items->concat($personalEvents->map->workplanItem())
            ->sortBy(fn (array $item) => $item['starts_at']->getTimestamp())->values());
    }

    public function changeHistory(Request $request): JsonResponse
    {
        $this->permit($request, 'history.view');
        RosterChangeEvent::expirePastPeriods($request->user()->id);
        $fullAccess = $request->user()->hasFullAccess();

        return response()->json(RosterChangeEvent::query()
            ->where('user_id', $request->user()->id)
            ->select([
                'id', 'period', 'status', 'created_at', 'changes',
                'acknowledgement_requested_at', 'acknowledged_at', 'superseded_at',
            ])
            ->latest()
            ->get()->map(function ($event) use ($fullAccess) {
                $data = $event->toArray();
                $data['details_locked'] = ! $fullAccess && $event->status !== 'pending';
                if ($data['details_locked']) $data['changes'] = [];
                return $data;
            }))->header('Cache-Control', 'private, no-store');
    }

    public function pendingChanges(Request $request): JsonResponse
    {
        $this->permit($request, 'history.view');
        RosterChangeEvent::expirePastPeriods($request->user()->id);

        return response()->json(['count' => RosterChangeEvent::where('user_id', $request->user()->id)->where('status', 'pending')->count()]);
    }

    public function acknowledgeChange(Request $request, int $event, \App\Services\ParserTaskScheduler $scheduler): JsonResponse
    {
        $this->permit($request, 'history.view');
        $change = RosterChangeEvent::where('user_id', $request->user()->id)->findOrFail($event);
        abort_unless($scheduler->scheduleRosterAcknowledgement($change), 409, 'Изменение уже подтверждается или устарело. Обновите историю.');

        return response()->json(['status' => 'acknowledgement_requested'], 202);
    }

    public function flightDocument(Request $request, int $flightSegment, string $type, \App\Services\FlightDocumentService $service)
    {
        $this->permit($request, 'workplan.view');
        $segment = FlightSegment::whereKey($flightSegment)->where('user_id', $request->user()->id)
            ->withActualRosterItem()->firstOrFail();
        $document = \App\Models\FlightDocument::where('flight_segment_id', $segment->id)
            ->where('user_id', $request->user()->id)->where('document_type', $type)->firstOrFail();
        abort_unless($service->available($document, $segment), 404, 'Локальная копия недоступна. Откройте документ в OpenSky.');
        $name = strtoupper($type).'-'.$segment->id.'.pdf';
        return response()->file(\Illuminate\Support\Facades\Storage::disk($document->storage_disk ?? 'flight_documents')->path($document->storage_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox",
        ])->setPrivate();
    }

    public function flight(Request $request, int $flightSegment): JsonResponse
    {
        $this->permit($request, 'workplan.view');

        $segment = FlightSegment::query()
            ->whereKey($flightSegment)
            ->where('user_id', $request->user()->id)
            ->withActualRosterItem()
            ->with(['crewMembers', 'deferredItems'])
            ->firstOrFail();

        return response()->json([
            'id' => $segment->id,
            'flight_number' => $segment->flight_number,
            'route_raw' => $segment->route_raw,
            'departure_name' => $segment->departure_name,
            'arrival_name' => $segment->arrival_name,
            'aircraft_type' => $segment->aircraft_type,
            'board' => $segment->board,
            'purpose' => $segment->purpose,
            'starts_at' => $segment->starts_at,
            'ends_at' => $segment->ends_at,
            'parking_minutes' => $segment->parking_minutes,
            'dep_stand' => $segment->dep_stand,
            'arr_stand' => $segment->arr_stand,
            'open_doc_url' => $segment->open_doc_url,
            'download_doc_url' => $segment->download_doc_url,
            'ofp_url' => $segment->ofp_url,
            'documents' => app(\App\Services\FlightDocumentService::class)->metadata($segment),
            'crew' => $segment->crewMembers->map(fn ($member) => [
                'role' => $member->role,
                'full_name' => $member->full_name,
                'training_notes' => $member->training_notes,
                'phones' => $member->phones ?? [],
                'personnel_number' => $member->personnel_number,
                'position' => $member->position,
                'qualification' => $member->qualification,
            ]),
            'deferred_items' => $segment->sortedDeferredItems()->map(fn ($item) => [
                'group_key' => $item->groupKey(),
                'group_name' => $item->group_name,
                'title' => $item->title,
                'ata' => $item->ata,
                'work_order' => $item->work_order,
                'issued_at' => $item->issued_at,
                'due_at' => $item->due_at,
                'mel' => $item->mel,
                'tah' => $item->tah,
                'tac' => $item->tac,
                'is_warning' => $item->is_warning,
            ]),
        ]);
    }

    private function actualRoster(Request $request)
    {
        return RosterItem::query()
            ->where('user_id', $request->user()->id)
            ->where('is_actual', true)
            ->where('is_removed_from_source', false);
    }

    private function permit(Request $request, string $permission): void
    {
        abort_unless($request->user()->hasPermission($permission), 403);
    }

    private function userData(User $user): array
    {
        abort_unless($user->status === 'active', 403);
        $permissions = $user->effectivePermissions();
        $calendarUrl = null;
        $subscription = $user->subscriptionSummary();
        $credential = $user->portalCredentials()->where('portal', 'rossiya_edu')->first();
        if ($user->role !== 'admin' && $subscription['full_access']) {
            $feed = CalendarFeed::query()->firstOrCreate(
                ['user_id' => $user->id, 'is_active' => true],
                [
                    'token' => Str::random(80),
                    'name' => 'Personal',
                    'include_crew' => false,
                    'include_phones' => false,
                    'include_deferred' => false,
                ]
            );
            $calendarUrl = rtrim((string) config('app.url'), '/').'/api/calendar/'.$feed->token.'.ics';
        }

        return [
            'id' => $user->id,
            'display_name' => $user->display_name,
            'portal_connection' => $credential ? ['login' => $credential->login, 'status' => $credential->status,
                'uses_portal_login' => $user->login === null && $user->role === 'user'] : null,
            'portal_profile' => $user->portalProfile ? [
                'full_name' => $user->portalProfile->full_name,
                'position' => $user->portalProfile->position,
                'personnel_number' => $user->portalProfile->personnel_number,
                'has_photo' => $user->portalProfile->photo_base64 !== null,
                'synced_at' => $user->portalProfile->synced_at,
            ] : null,
            'timezone' => $user->timezone,
            'calendar_url' => $calendarUrl,
            'subscription' => $subscription,
            'report_preview' => match ($user->pilotRole()) {
                'pilot' => 'С расширенной подпиской вы сможете увидеть ваши записи.',
                'unit-head' => 'С расширенной подпиской вы сможете увидеть записи по вашему лётному отряду.',
                'senior-leader' => 'С расширенной подпиской вы сможете увидеть все записи.',
                default => 'С расширенной подпиской вы сможете увидеть записи, доступные вам после назначения должности администратором.',
            },
            'users_access' => [
                'manage' => $user->hasPermission('users.view') && $user->hasPermission('users.manage'),
                'assign_roles' => $user->isAdmin(),
            ],
            'airfase_access' => [
                'read' => $user->hasPermission('airfase.view') && $user->hasPermission('airfase.read'),
                'import' => $user->hasPermission('airfase.view') && $user->hasPermission('airfase.import'),
            ],
            'reports_access' => collect(['green-zone', 'rrj-express'])->mapWithKeys(fn ($report) => [$report => [
                'read' => $user->hasPermission("$report.view") && $user->hasPermission("$report.read"),
                'import' => $user->hasPermission("$report.view") && $user->hasPermission("$report.import"),
            ]]),
            'navigation' => array_values(array_filter([
                'profile',
                $user->status === 'active' ? 'meteo' : null,
                $user->status === 'active' && ($user->isAdmin() || $user->id === 2) ? 'sppi' : null,
                $user->hasFlightTimeAccess() ? 'flight-time' : null,
                $user->hasReportsAccess() ? 'pilot-checks' : null,
                in_array('dashboard.view', $permissions, true) ? 'dashboard' : null,
                in_array('workplan.view', $permissions, true) ? 'workplan' : null,
                in_array('history.view', $permissions, true) ? 'history' : null,
                in_array('airfase.view', $permissions, true) ? 'airfase' : null,
                in_array('green-zone.view', $permissions, true) ? 'green-zone' : null,
                in_array('rrj-express.view', $permissions, true) ? 'rrj-express' : null,
                in_array('users.view', $permissions, true) ? 'admin.users' : null,
                $user->isAdmin() ? 'admin.permissions' : null,
                $user->isAdmin() ? 'admin.subscriptions' : null,
            ])),
        ];
    }

    private function authenticated(User $user): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken('web')->plainTextToken,
            'user' => $this->userData($user),
        ]);
    }
}
