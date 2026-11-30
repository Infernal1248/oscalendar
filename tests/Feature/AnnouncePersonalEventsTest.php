<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\WebPushSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Artisan, DB, File, Http};
use Tests\TestCase;

class AnnouncePersonalEventsTest extends TestCase
{
    public function test_preview_and_delivery_respect_access_and_preferences_and_retry_only_failures(): void
    {
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.telegram_bot.token' => '123456:fixture-bot-token',
            'services.telegram_bot.api_base' => 'https://bot-hub.test',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate');
        $storage = sys_get_temp_dir().'/oscalendar-announcement-'.bin2hex(random_bytes(8));
        $this->app->useStoragePath($storage);
        Http::preventStrayRequests();

        try {
            $active = User::create(['status' => 'active']);
            $muted = User::create(['status' => 'active']);
            $muted->forceFill(['telegram_notifications_enabled' => false])->save();
            $blocked = User::create(['status' => 'blocked']);
            $withoutWorkplan = $this->grantPermissions(User::create(['status' => 'active']), []);
            $devices = [];
            foreach ([101 => $active, 102 => $muted, 103 => $blocked, 104 => $withoutWorkplan] as $chatId => $user) {
                TelegramAccount::create(['user_id' => $user->id, 'telegram_id' => $chatId]);
                $endpoint = 'https://push.example.test/'.$chatId;
                $devices[$chatId] = PushSubscription::create([
                    'user_id' => $user->id, 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint),
                    'keys' => ['auth' => 'fixture-key', 'p256dh' => 'fixture-public-key'],
                ])->id;
            }

            Http::fake(['https://bot-hub.test/*' => function (Request $request) {
                $this->assertSame(101, $request['chat_id']);
                $this->assertStringContainsString('<b>В OSCalendar появились личные события</b>', $request['text']);
                $this->assertStringContainsString('<a href="https://oscalendar.ru/workplan">Открыть рабочий план</a>', $request['text']);

                return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
            }]);
            $pushCalls = [];
            $failPush = true;
            $this->mock(WebPushSender::class, function ($mock) use (&$pushCalls, &$failPush, $devices) {
                $mock->shouldReceive('configured')->andReturn(true);
                $mock->shouldReceive('send')->andReturnUsing(function ($device, $payload) use (&$pushCalls, &$failPush, $devices) {
                    $this->assertSame('Личные события в OSCalendar', $payload['title']);
                    $this->assertSame('/workplan', $payload['url']);
                    $this->assertStringContainsString('Добавляйте личные события в рабочий план.', $payload['body']);
                    $pushCalls[] = $device->id;

                    return $failPush && $device->id === $devices[102] ? 'failed' : 'sent';
                });
            });
            $command = 'notifications:announce-personal-events';
            $this->artisan($command)->expectsOutput('Получатели Telegram: 1. Устройства push: 2.')
                ->expectsOutputToContain('Личные события в OSCalendar')
                ->expectsOutputToContain('В OSCalendar появились личные события')->assertSuccessful();
            Http::assertNothingSent();
            $this->assertSame([], $pushCalls);
            $this->assertDirectoryDoesNotExist($storage.'/app/private/notification-announcements');

            $this->artisan($command, ['--send' => true])->assertFailed();
            $failPush = false;
            $this->artisan($command, ['--send' => true])->assertSuccessful();
            $this->artisan($command, ['--send' => true])->assertSuccessful();
            Http::assertSentCount(1);
            $this->assertSame([$devices[101], $devices[102], $devices[102]], $pushCalls);
        } finally {
            File::deleteDirectory($storage);
        }
    }
}
