<?php

namespace Tests\Feature;

use App\Models\PortalCredential;
use App\Models\FlightSegment;
use App\Models\RosterChangeEvent;
use App\Models\RosterItem;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;
use Tests\TestCase;

class AccountApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('The pdo_sqlite extension is required.');
        }

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
    }

    public function test_portal_credentials_login_and_permissions_protect_account_api(): void
    {
        $user = User::query()->create([
            'display_name' => 'Web User',
            'permissions' => ['dashboard.view', 'profile.view'],
        ]);
        PortalCredential::query()->create([
            'user_id' => $user->id,
            'portal' => 'rossiya_edu',
            'login' => '124312',
            'password_encrypted' => Crypt::encryptString('secret'),
            'status' => 'active',
        ]);

        $this->grantPermissions($user, ['dashboard.view', 'profile.view']);

        $token = $this->postJson('/api/auth/login', ['login' => '124312', 'password' => 'secret'])
            ->assertOk()
            ->assertJsonPath('user.display_name', 'Web User')
            ->assertJsonPath('user.navigation.0', 'profile')
            ->assertJsonMissingPath('user.role')
            ->assertJsonMissingPath('user.permissions')
            ->json('token');

        $this->withToken($token)->getJson('/api/dashboard')->assertOk();
        $this->withToken($token)->getJson('/api/workplan')->assertForbidden();
        $this->postJson('/api/auth/login', ['login' => '124312', 'password' => 'wrong'])->assertUnprocessable();
    }

    public function test_separate_local_admin_can_login_without_portal_credentials(): void
    {
        User::query()->create([
            'display_name' => 'Administrator',
            'login' => 'oscalendar-admin',
            'password' => Hash::make('strong-password'),
            'role' => 'admin',
        ]);

        $this->postJson('/api/auth/login', [
            'login' => 'oscalendar-admin',
            'password' => 'strong-password',
        ])
            ->assertOk()
            ->assertJsonPath('user.users_access.assign_roles', true)
            ->assertJsonMissingPath('user.role')
            ->assertJsonMissingPath('user.permissions');
    }

    public function test_local_test_account_is_separated_from_the_shared_portal_login(): void
    {
        $developer = User::create([
            'display_name' => 'Владимир', 'timezone' => 'Asia/Krasnoyarsk',
            'permissions' => ['profile.view', 'airfase.view', 'airfase.read'],
        ]);
        $owner = User::create(['display_name' => 'Ромарио', 'permissions' => ['profile.view']]);
        $this->grantPermissions($developer, ['profile.view', 'airfase.view', 'airfase.read']);
        $this->grantPermissions($owner, ['profile.view']);
        foreach ([$developer, $owner] as $user) {
            $user->portalCredentials()->create([
                'portal' => 'rossiya_edu', 'login' => 'shared-portal',
                'password_encrypted' => Crypt::encryptString('portal-password'), 'status' => 'active',
            ]);
        }
        $developer->telegramAccounts()->create(['telegram_id' => 101, 'username' => 'Infernal1248']);
        $roster = $developer->rosterItems()->create(['source' => 'rossiya_edu', 'kind' => 'flight_ring', 'starts_at' => now()]);
        $portalData = $developer->portalCredentials()->first()->getAttributes();
        $userData = $developer->fresh()->only(['role', 'status', 'permissions', 'timezone', 'display_name']);
        $oldWebToken = $developer->createToken('web')->accessToken;
        $ownerToken = $owner->createToken('web')->accessToken;

        $this->postJson('/api/auth/login', ['login' => 'shared-portal', 'password' => 'portal-password'])
            ->assertUnprocessable()->assertJsonMissingPath('token');

        $this->artisan('account:set-local-login', ['user' => '@Infernal1248', 'login' => 'oscalendar-vladimir'])
            ->expectsConfirmation("Set local login for user #{$developer->id} (Владимир)?", 'yes')
            ->expectsQuestion('Password (minimum 12 characters)', 'local-test-password')
            ->expectsQuestion('Confirm password', 'local-test-password')
            ->assertSuccessful();

        $this->assertSame($portalData, $developer->portalCredentials()->first()->getAttributes());
        $this->assertSame($userData, $developer->fresh()->only(array_keys($userData)));
        $this->assertTrue(Hash::check('local-test-password', $developer->fresh()->password));
        $this->assertSame(1, $developer->telegramAccounts()->count());
        $this->assertSame($roster->id, $developer->rosterItems()->first()->id);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldWebToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $ownerToken->id]);
        $this->assertNull($owner->fresh()->login);

        $this->postJson('/api/auth/login', ['login' => 'shared-portal', 'password' => 'portal-password'])
            ->assertOk()->assertJsonPath('user.id', $owner->id);
        $this->postJson('/api/auth/login', ['login' => 'oscalendar-vladimir', 'password' => 'local-test-password'])
            ->assertOk()->assertJsonPath('user.id', $developer->id)
            ->assertJsonPath('user.navigation', ['profile', 'meteo', 'airfase', 'green-zone', 'rrj-express'])
            ->assertJsonMissingPath('user.role')->assertJsonMissingPath('user.permissions');
        $this->postJson('/api/auth/login', ['login' => 'oscalendar-vladimir', 'password' => 'portal-password'])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['login' => 'shared-portal', 'password' => 'local-test-password'])->assertUnprocessable();
        foreach (['blocked', 'banned', 'pending'] as $status) {
            $developer->update(['status' => $status]);
            $this->postJson('/api/auth/login', ['login' => 'oscalendar-vladimir', 'password' => 'local-test-password'])->assertUnprocessable();
        }
        $owner->update(['status' => 'blocked']);
        $this->postJson('/api/auth/login', ['login' => 'shared-portal', 'password' => 'portal-password'])->assertUnprocessable();
    }

    public function test_local_login_command_validates_target_collisions_and_password_before_writing(): void
    {
        $user = User::create(['display_name' => 'Test', 'status' => 'blocked']);
        $user->portalCredentials()->create([
            'portal' => 'rossiya_edu', 'login' => 'portal-login',
            'password_encrypted' => Crypt::encryptString('portal-password'), 'status' => 'active',
        ]);
        $admin = User::create(['role' => 'admin', 'login' => 'existing-admin']);
        $token = $user->createToken('web')->accessToken;
        foreach ([['missing', 'test-login'], ['@missing', 'test-login'], ['999999', 'test-login'],
            [$user->id, 'portal-login'], [$user->id, 'existing-admin'], [$admin->id, 'test-login']] as [$target, $login]) {
            $this->artisan('account:set-local-login', ['user' => $target, 'login' => $login])->assertFailed();
        }
        foreach ([['short', 'short'], ['long-password-1', 'long-password-2']] as [$password, $confirmation]) {
            $this->artisan('account:set-local-login', ['user' => $user->id, 'login' => 'test-login'])
                ->expectsConfirmation("Set local login for user #{$user->id} (Test)?", 'yes')
                ->expectsQuestion('Password (minimum 12 characters)', $password)
                ->expectsQuestion('Confirm password', $confirmation)
                ->assertFailed();
        }
        $this->assertNull($user->fresh()->login);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id]);

        $this->artisan('account:set-local-login', ['user' => $user->id, 'login' => 'test-login'])
            ->expectsConfirmation("Set local login for user #{$user->id} (Test)?", 'yes')
            ->expectsQuestion('Password (minimum 12 characters)', 'local-test-password')
            ->expectsQuestion('Confirm password', 'local-test-password')
            ->assertSuccessful();
        $this->assertSame('blocked', $user->fresh()->status);
    }

    public function test_only_admin_can_manage_user_status_and_permissions(): void
    {
        $admin = User::query()->create(['display_name' => 'Administrator', 'role' => 'admin']);
        $user = User::query()->create(['display_name' => 'Crew Member']);

        $this->actingAs($user)->getJson('/api/admin/users')->assertForbidden();

        $this->actingAs($admin)->patchJson("/api/admin/users/{$user->id}", [
            'status' => 'blocked',
            'role_ids' => [],
        ])
            ->assertOk()
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('permissions', []);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'status' => 'blocked',
        ]);
    }

    public function test_sppi_navigation_requires_admin_or_active_extended_subscription(): void
    {
        $admin = User::create(['status' => 'active', 'role' => 'admin']);
        $tester = User::create(['status' => 'active']);
        $basic = User::create(['status' => 'active']);
        $extended = User::create(['status' => 'active']);
        $this->grantSubscription($basic);
        $basic->subscriptionPayments()->update(['tier' => 'basic']);
        $this->grantSubscription($extended);
        $extended->subscriptionPayments()->update(['tier' => 'extended']);
        $this->assertSame(2, $tester->id);
        foreach ([$admin, $tester, $basic, $extended] as $user) {
            $navigation = $this->actingAs($user)->getJson('/api/account')->assertOk()->json('navigation');
            $this->assertSame($user === $admin || $user === $extended, in_array('sppi', $navigation, true));
        }
        $extended->subscriptionPayments()->update(['ends_at' => now()->subDay()]);
        $this->assertNotContains('sppi', $this->actingAs($extended->fresh())->getJson('/api/account')->assertOk()->json('navigation'));
    }

    public function test_workplan_includes_old_history_but_excludes_removed_and_other_users(): void
    {
        $user = User::create(['status'=>'active', 'role'=>'admin']);
        $other = User::create(['status'=>'active', 'role'=>'admin']);
        $attributes = ['user_id'=>$user->id, 'source'=>'rossiya_edu', 'kind'=>'flight_ring',
            'is_actual'=>true, 'is_removed_from_source'=>false,
            'starts_at'=>now()->subMonths(5), 'ends_at'=>now()->subMonths(5)->addHours(3)];
        $old = RosterItem::create($attributes);
        RosterItem::create(array_replace($attributes, ['is_removed_from_source'=>true]));
        RosterItem::create(array_replace($attributes, ['is_actual'=>false]));
        RosterItem::create(array_replace($attributes, ['user_id'=>$other->id]));
        $this->actingAs($user)->getJson('/api/workplan')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $old->id);
    }

    public function test_workplan_returns_segment_summary_and_loads_full_details_separately(): void
    {
        $user = User::query()->create(['display_name' => 'Crew Member']);
        $rosterItem = RosterItem::query()->create([
            'user_id' => $user->id,
            'source' => 'rossiya_edu',
            'source_external_id' => 'ring-1',
            'kind' => 'flight_ring',
            'starts_at' => now()->addDay(),
        ]);
        $segment = FlightSegment::query()->create([
            'user_id' => $user->id,
            'roster_item_id' => $rosterItem->id,
            'source' => 'rossiya_edu',
            'source_para_id' => 'ring-1',
            'flight_number' => 'FV1234',
            'starts_at' => now()->addDay(),
            'ofp_url' => 'https://edu.rossiya-airlines.com/ops/detail/ofp-1/',
        ]);
        $segment->crewMembers()->create([
            'role' => 'КВС',
            'full_name' => 'Иванов Иван Иванович',
            'phones' => ['+79990000000'],
        ]);
        $assignment = '3.1.6.2.1.4 Подготовка ВП к активному пилотированию на этапах взлета и посадки';
        $segment->crewMembers()->create([
            'role' => 'ВП',
            'full_name' => 'Петров П. П.',
            'training_notes' => $assignment,
        ]);
        $segment->deferredItems()->createMany([
            ['group_name' => 'DEFERRED DEFECTS', 'work_order' => '10', 'issued_at' => '2026-08-03'],
            ['group_name' => 'OTHER DEFERRED DEFECTS', 'work_order' => '2', 'issued_at' => '2026-08-03'],
            ['group_name' => 'DEFERRED ITEMS ACCORDING NEF', 'work_order' => '12', 'issued_at' => '2026-08-01'],
            ['group_name' => 'DEFERRED ITEMS ACCORDING MEL', 'issued_at' => '2026-08-03'],
            ['group_name' => 'DEFERRED ITEMS ACCORDING MEL/CDL', 'work_order' => '1'],
        ]);

        $this->actingAs($user)->getJson('/api/workplan')
            ->assertOk()
            ->assertJsonStructure(['0' => ['updated_at']])
            ->assertJsonPath('0.all_day', false)
            ->assertJsonPath('0.segments.0.flight_number', 'FV1234')
            ->assertJsonMissingPath('0.segments.0.crew');

        $rosterItem->update(['source_payload' => ['all_day' => true]]);
        $this->getJson('/api/workplan')->assertOk()->assertJsonPath('0.all_day', true);

        $details = $this->actingAs($user)->getJson("/api/workplan/flights/{$segment->id}")
            ->assertOk()
            ->assertJsonPath('crew.0.full_name', 'Иванов Иван Иванович')
            ->assertJsonPath('crew.0.phones.0', '+79990000000')
            ->assertJsonPath('crew.0.training_notes', null)
            ->assertJsonPath('crew.1.full_name', 'Петров П. П.')
            ->assertJsonPath('crew.1.training_notes', $assignment)
            ->assertJsonPath('ofp_url', 'https://edu.rossiya-airlines.com/ops/detail/ofp-1/');
        $defects = $details->json('deferred_items');
        $this->assertSame(['nef', 'defects', 'defects', 'mel', 'mel'], array_column($defects, 'group_key'));
        $this->assertSame(['12', '2', '10', null, '1'], array_column($defects, 'work_order'));
        $this->assertSame('DEFERRED DEFECTS', $defects[2]['group_name']);

        $this->grantSubscription($user);
        $this->actingAs($user)->patchJson('/api/account', ['timezone' => 'Asia/Krasnoyarsk'])
            ->assertOk()
            ->assertJsonPath('timezone', 'Asia/Krasnoyarsk')
            ->assertJsonPath('calendar_url', fn ($value) => is_string($value) && str_ends_with($value, '.ics'));
    }

    public function test_user_can_view_roster_change_history(): void
    {
        $user = User::query()->create(['display_name' => 'Crew Member']);
        $this->grantSubscription($user);
        RosterChangeEvent::query()->create([
            'user_id' => $user->id,
            'source' => 'rossiya_edu',
            'period' => '2026-08',
            'change_hash' => str_repeat('a', 64),
            'status' => 'acknowledged',
            'changes' => [[
                'changed_fields' => [
                    'route_raw' => ['label' => 'Маршрут', 'before' => 'SVO - LED', 'after' => 'SVO - KZN'],
                ],
            ]],
            'acknowledged_at' => now(),
        ]);

        $this->actingAs($user)->getJson('/api/change-history')
            ->assertOk()
            ->assertJsonPath('0.period', '2026-08')
            ->assertJsonPath('0.status', 'acknowledged')
            ->assertJsonPath('0.changes.0.changed_fields.route_raw.after', 'SVO - KZN');
    }
}
