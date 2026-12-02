<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MeteoReports;
use Illuminate\Support\Facades\{Artisan, DB, Http};
use Tests\TestCase;

class MeteoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate');
        Http::preventStrayRequests();
    }

    public function test_request_resolves_codes_and_names_and_returns_partial_results_on_each_refresh(): void
    {
        $this->mock(MeteoReports::class)->shouldReceive('fetch')
            ->twice()->with(['UUEE', 'ULLI'])
            ->andReturn(['UUEE' => 'METAR UUEE 251200Z 00000KT', 'ULLI' => null],
                ['UUEE' => 'METAR UUEE 251230Z 00000KT', 'ULLI' => null]);
        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $payload = ['airports' => 'Москва (Шереметьево), SVO, LED, АБАН, UNKNOWN'];

        $response = $this->postJson('/api/meteo', $payload)->assertOk()->assertJsonCount(4, 'results')
            ->assertJsonPath('results.0.icao', 'UUEE')
            ->assertJsonPath('results.0.status', 'ok')
            ->assertJsonPath('results.0.report', 'METAR UUEE 251200Z 00000KT')
            ->assertJsonPath('results.1.icao', 'ULLI')
            ->assertJsonPath('results.1.status', 'unavailable')
            ->assertJsonPath('results.2.status', 'missing_icao')
            ->assertJsonPath('results.3.status', 'unknown_airport');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->postJson('/api/meteo', $payload)->assertOk()
            ->assertJsonPath('results.0.report', 'METAR UUEE 251230Z 00000KT');
    }

    public function test_access_and_input_limits_are_enforced_without_calling_the_source(): void
    {
        $this->mock(MeteoReports::class)->shouldNotReceive('fetch');
        $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertUnauthorized();
        $this->getJson('/api/meteo')->assertUnauthorized();
        $this->postJson('/api/meteo/refresh')->assertUnauthorized();
        $this->actingAs(User::create(['status' => 'blocked']), 'sanctum');
        $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertForbidden();
        $this->getJson('/api/meteo')->assertForbidden();
        $this->postJson('/api/meteo/refresh')->assertForbidden();

        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $this->getJson('/api/meteo')->assertOk()->assertExactJson(['request' => null]);
        $this->postJson('/api/meteo/refresh')->assertNotFound();
        foreach (['', ', ,', str_repeat('SVO ', 11)] as $input) {
            $this->postJson('/api/meteo', ['airports' => $input])->assertUnprocessable()
                ->assertJsonValidationErrors('airports');
        }
        $this->postJson('/api/meteo', ['airports' => 'UNKNOWN'])->assertOk()
            ->assertJsonPath('results.0.status', 'unknown_airport');
    }

    public function test_last_request_is_shared_by_the_account_and_replaced_only_when_reports_are_received(): void
    {
        $five = ['UUEE', 'ULLI', 'USSS', 'UNKL', 'UNNT'];
        $six = [...$five, 'UUWW'];
        $fiveAirports = 'SVO LED SVX KJA OVB';
        $sixAirports = 'SVO LED SVX KJA OVB VKO';
        $meteo = $this->mock(MeteoReports::class);
        $meteo->shouldReceive('fetch')->twice()->with($five)->andReturn(
            array_fill_keys($five, 'METAR 251200Z'),
            array_fill_keys($five, 'METAR 251230Z'),
        );
        $meteo->shouldReceive('fetch')->twice()->with($six)->andReturn(
            array_fill_keys($six, 'METAR 251300Z'),
            array_fill_keys($six, null),
        );
        $meteo->shouldReceive('fetch')->once()->with(['UUEE'])->andThrow(new \RuntimeException);
        $user = User::create(['status' => 'active']);
        $tablet = $user->createToken('tablet')->plainTextToken;
        $computer = $user->createToken('computer')->plainTextToken;

        $initial = $this->withToken($tablet)->postJson('/api/meteo', ['airports' => $fiveAirports])
            ->assertOk()->assertJsonCount(5, 'results')->assertJsonPath('saved', true);
        $this->postJson('/api/meteo/templates', ['name' => 'Маршрут', 'airports' => $fiveAirports])->assertCreated();
        $this->app['auth']->forgetGuards();
        $restored = $this->withToken($computer)->getJson('/api/meteo')->assertOk()
            ->assertJsonPath('request.airports', $fiveAirports)
            ->assertJsonPath('request.received_at', $initial->json('received_at'))
            ->assertJsonPath('request.results', $initial->json('results'));
        $this->assertTrue($restored->headers->hasCacheControlDirective('no-store'));
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('templates.0.airports', $fiveAirports);
        $this->postJson('/api/meteo/refresh', ['airports' => 'VKO'])->assertOk()
            ->assertJsonPath('airports', $fiveAirports)->assertJsonCount(5, 'results')
            ->assertJsonPath('results.0.report', 'METAR 251230Z');

        $replacement = $this->postJson('/api/meteo', ['airports' => $sixAirports])->assertOk()
            ->assertJsonPath('airports', $sixAirports)->assertJsonCount(6, 'results');
        $this->postJson('/api/meteo/refresh')->assertOk()->assertJsonPath('saved', false);
        $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertServiceUnavailable();
        $this->getJson('/api/meteo')->assertOk()
            ->assertJsonPath('request.airports', $sixAirports)->assertJsonCount(6, 'request.results')
            ->assertJsonPath('request.received_at', $replacement->json('received_at'))
            ->assertJsonPath('request.results', $replacement->json('results'));
        $this->assertDatabaseCount('meteo_last_requests', 1);
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', [$sixAirports, $fiveAirports]);

        $this->flushHeaders()->actingAs(User::create(['status' => 'active']), 'sanctum')
            ->getJson('/api/meteo')->assertOk()->assertExactJson(['request' => null]);
        $this->getJson('/api/meteo/lists')->assertOk()->assertExactJson(['templates' => [], 'recent' => []]);
    }

    public function test_recent_lists_deduplicate_airport_aliases_in_route_order_and_keep_partial_requests(): void
    {
        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $this->mock(MeteoReports::class)->shouldReceive('fetch')->times(4)
            ->andReturnUsing(fn ($codes) => array_fill_keys($codes, 'METAR'));
        foreach (['SVO LED', 'LED SVO', 'SVO, UNKNOWN', 'uuee, ulli'] as $airports) {
            $this->postJson('/api/meteo', ['airports' => $airports])->assertOk()->assertJsonPath('saved', true);
        }
        $this->postJson('/api/meteo', ['airports' => 'UNKNOWN'])->assertOk()->assertJsonPath('saved', false);
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['uuee, ulli', 'SVO, UNKNOWN', 'LED SVO']);
    }

    public function test_templates_outlive_the_ten_recent_lists(): void
    {
        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $this->mock(MeteoReports::class)->shouldReceive('fetch')->times(11)->andReturn(['UUEE' => 'METAR']);
        $this->postJson('/api/meteo/templates', ['name' => 'Резерв', 'airports' => 'SVO, X1'])->assertCreated();
        $queries = [];
        for ($i = 1; $i <= 11; $i++) {
            $airports = 'SVO, X'.$i;
            $queries[] = $airports;
            $this->postJson('/api/meteo', ['airports' => $airports])->assertOk()->assertJsonPath('saved', true);
            $this->travel(1)->minutes();
        }
        $this->getJson('/api/meteo/lists')->assertOk()
            ->assertJsonPath('templates.0.airports', $queries[0])
            ->assertJsonPath('recent', array_slice(array_reverse($queries), 0, 10));
    }

    public function test_preexisting_snapshot_is_in_history_even_when_the_first_action_is_a_new_query(): void
    {
        $this->mock(MeteoReports::class)->shouldReceive('fetch')->twice()->with(['ULLI'])->andReturn(['ULLI' => 'METAR LED']);
        foreach ([false, true] as $openListsFirst) {
            $user = User::create(['status' => 'active']);
            DB::table('meteo_last_requests')->insert([
                'user_id' => $user->id, 'airports' => 'SVO', 'received_at' => '2026-11-25 16:00:00',
                'results' => json_encode([['icao' => 'UUEE', 'name' => 'Шереметьево', 'status' => 'ok', 'report' => 'METAR SVO']]),
            ]);
            $this->actingAs($user, 'sanctum');
            if ($openListsFirst) {
                $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['SVO']);
            }
            $this->postJson('/api/meteo', ['airports' => 'LED'])->assertOk();
            $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['LED', 'SVO']);
        }
    }

    public function test_template_changes_are_account_scoped_and_do_not_change_the_saved_weather(): void
    {
        $owner = User::create(['status' => 'active']);
        $this->actingAs($owner, 'sanctum');
        $this->mock(MeteoReports::class)->shouldReceive('fetch')->once()->with(['UUEE'])->andReturn(['UUEE' => 'METAR SVO']);
        $snapshot = $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertOk()->json('received_at');
        $template = $this->postJson('/api/meteo/templates', ['name' => ' Основной маршрут ', 'airports' => 'SVO LED'])
            ->assertCreated()->assertJsonPath('name', 'Основной маршрут')->json();
        $path = '/api/meteo/templates/'.$template['id'];
        $payload = ['name' => 'С запасным', 'airports' => 'SVO LED SVX'];
        $this->putJson($path, $payload)->assertOk()->assertJsonPath('airports', $payload['airports']);
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('templates.0.name', $payload['name'])
            ->assertJsonPath('templates.0.airports', $payload['airports'])->assertJsonPath('recent', ['SVO']);

        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonCount(0, 'templates');
        $this->putJson($path, $payload)->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->actingAs($owner, 'sanctum');
        $this->deleteJson($path)->assertNoContent();
        $this->getJson('/api/meteo/lists')->assertOk()->assertExactJson(['templates' => [], 'recent' => ['SVO']]);
        $this->getJson('/api/meteo')->assertOk()->assertJsonPath('request.received_at', $snapshot);
    }

    public function test_template_endpoints_require_active_account_and_validate_inputs_without_fetching_weather(): void
    {
        $this->mock(MeteoReports::class)->shouldNotReceive('fetch');
        $payload = ['name' => 'Пулково', 'airports' => 'LED'];
        foreach ([401, 403] as $status) {
            if ($status === 403) {
                $this->actingAs(User::create(['status' => 'blocked']), 'sanctum');
            }
            $this->getJson('/api/meteo/lists')->assertStatus($status);
            $this->postJson('/api/meteo/templates', $payload)->assertStatus($status);
            $this->putJson('/api/meteo/templates/1', $payload)->assertStatus($status);
            $this->deleteJson('/api/meteo/templates/1')->assertStatus($status);
        }
        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        foreach (['  ', str_repeat('а', 81)] as $name) {
            $this->postJson('/api/meteo/templates', ['name' => $name, 'airports' => 'SVO'])
                ->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        foreach ([', ,', str_repeat('SVO ', 11), str_repeat('A', 401)] as $input) {
            $this->postJson('/api/meteo/templates', ['name' => 'Основной', 'airports' => $input])
                ->assertUnprocessable()->assertJsonValidationErrors('airports');
        }
    }

    public function test_refresh_repeats_the_displayed_list_if_another_device_previously_selected_a_different_one(): void
    {
        $this->actingAs(User::create(['status' => 'active']), 'sanctum');
        $meteo = $this->mock(MeteoReports::class);
        $meteo->shouldReceive('fetch')->twice()->with(['UUEE'])->andReturn(['UUEE' => 'Old SVO'], ['UUEE' => 'Fresh SVO']);
        $meteo->shouldReceive('fetch')->once()->with(['ULLI'])->andReturn(['ULLI' => 'LED']);
        $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertOk();
        $this->postJson('/api/meteo', ['airports' => 'LED'])->assertOk();
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['LED', 'SVO']);
        $this->postJson('/api/meteo/refresh', ['displayed_airports' => 'SVO'])->assertOk()
            ->assertJsonPath('airports', 'SVO')->assertJsonPath('results.0.report', 'Fresh SVO');
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['SVO', 'LED']);
    }

    public function test_an_in_flight_refresh_keeps_a_newer_list_submitted_on_another_device(): void
    {
        $user = User::create(['status' => 'active']);
        $this->actingAs($user, 'sanctum');
        $meteo = $this->mock(MeteoReports::class);
        $meteo->shouldReceive('fetch')->once()->with(['UUEE'])->andReturn(['UUEE' => 'METAR 251200Z']);
        $this->postJson('/api/meteo', ['airports' => 'SVO'])->assertOk();

        $meteo->shouldReceive('fetch')->once()->with(['ULLI'])->andReturn(['ULLI' => 'METAR 251230Z']);
        $meteo->shouldReceive('fetch')->once()->with(['UUEE'])->andReturnUsing(function () {
            $this->postJson('/api/meteo', ['airports' => 'LED'])->assertOk();

            return ['UUEE' => 'METAR 251240Z'];
        });

        $this->postJson('/api/meteo/refresh')->assertOk()
            ->assertJsonPath('airports', 'LED')->assertJsonPath('results.0.icao', 'ULLI');
        $this->getJson('/api/meteo')->assertOk()->assertJsonPath('request.airports', 'LED')
            ->assertJsonPath('request.results.0.report', 'METAR 251230Z');
        $this->getJson('/api/meteo/lists')->assertOk()->assertJsonPath('recent', ['LED', 'SVO']);
    }
}
