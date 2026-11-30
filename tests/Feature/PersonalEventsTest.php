<?php

namespace Tests\Feature;

use App\Models\CalendarFeed;
use App\Models\RosterItem;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PersonalEventsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        $this->travelTo(now('UTC')->setDate(2026, 11, 30)->startOfDay());
    }

    public function test_personal_event_appears_in_the_workplan_dashboard_and_calendar_and_can_be_changed(): void
    {
        $user = User::create(['status' => 'active']);
        $this->grantSubscription($user);
        CalendarFeed::create(['user_id' => $user->id, 'token' => 'owner-calendar']);
        $workItem = RosterItem::create([
            'user_id' => $user->id, 'kind' => 'other', 'title' => 'OpenSky fixture',
            'starts_at' => '2026-11-30 12:00:00',
        ]);
        $this->actingAs($user, 'sanctum');
        $attributes = [
            'title' => 'Meeting', 'starts_at' => '2026-11-30T17:00', 'ends_at' => '2026-11-30T18:00',
            'timezone' => 'Asia/Krasnoyarsk', 'description' => "Topic; first\nSecond", 'location' => 'Room, 10',
        ];
        $created = $this->postJson('/api/workplan/personal-events', $attributes)->assertCreated()
            ->assertJsonPath('kind', 'personal_event')
            ->assertJsonPath('starts_at', '2026-11-30T10:00:00.000000Z')
            ->assertJsonPath('ends_at', '2026-11-30T11:00:00.000000Z');
        $id = $created->json('personal_event_id');
        $this->getJson('/api/workplan')->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.id', 'personal-'.$id)->assertJsonPath('1.id', $workItem->id);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('personal_events.0.title', 'Meeting')
            ->assertJsonPath('next_item.id', $workItem->id);
        $ics = $this->get('/api/calendar/owner-calendar.ics')->assertOk()->getContent();
        $this->assertStringContainsString('UID:personal-event-'.$id.'@oscalendar', $ics);
        $this->assertStringContainsString('DTSTART:20261130T100000Z', $ics);
        $this->assertStringContainsString('DTEND:20261130T110000Z', $ics);
        $this->assertStringContainsString('DESCRIPTION:Topic\; first\nSecond', $ics);
        $this->assertStringContainsString('LOCATION:Room\, 10', $ics);

        $attributes['title'] = 'Changed meeting';
        $attributes['starts_at'] = '2026-11-30T18:00';
        $attributes['ends_at'] = '2026-11-30T19:00';
        $this->patchJson('/api/workplan/personal-events/'.$id, $attributes)->assertOk()
            ->assertJsonPath('id', 'personal-'.$id);
        $this->get('/api/calendar/owner-calendar.ics')->assertOk()->assertSee('SUMMARY:Changed meeting', false);
        $this->deleteJson('/api/workplan/personal-events/'.$id)->assertNoContent();
        $this->getJson('/api/workplan')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $workItem->id);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(0, 'personal_events');
        $this->get('/api/calendar/owner-calendar.ics')->assertOk()->assertDontSee('UID:personal-event-'.$id.'@oscalendar', false);
    }

    public function test_only_the_owner_with_workplan_access_can_change_an_event_and_times_are_validated(): void
    {
        $user = $this->grantPermissions(User::create(['status' => 'active']), []);
        $attributes = [
            'title' => 'Owner fixture', 'starts_at' => '2026-11-30T10:00', 'ends_at' => '2026-11-30T11:00',
            'timezone' => 'UTC',
        ];
        $this->postJson('/api/workplan/personal-events', $attributes)->assertUnauthorized();
        $this->actingAs($user, 'sanctum')->postJson('/api/workplan/personal-events', $attributes)->assertForbidden();
        $this->grantSubscription($user);
        $this->postJson('/api/workplan/personal-events', array_replace($attributes, ['ends_at' => $attributes['starts_at']]))
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->postJson('/api/workplan/personal-events', array_replace($attributes, [
            'starts_at' => '2027-03-28T02:30', 'ends_at' => '2027-03-28T03:30', 'timezone' => 'Europe/Berlin',
        ]))->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $id = $this->postJson('/api/workplan/personal-events', $attributes)->assertCreated()->json('personal_event_id');

        $other = User::create(['status' => 'active']);
        $this->grantSubscription($other);
        CalendarFeed::create(['user_id' => $other->id, 'token' => 'other-calendar']);
        $this->actingAs($other, 'sanctum');
        $this->getJson('/api/workplan')->assertOk()->assertJsonCount(0);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(0, 'personal_events');
        $this->patchJson('/api/workplan/personal-events/'.$id, $attributes)->assertNotFound();
        $this->deleteJson('/api/workplan/personal-events/'.$id)->assertNotFound();
        $this->get('/api/calendar/other-calendar.ics')->assertOk()->assertDontSee('Owner fixture', false);
    }
}
