<?php

namespace App\Console\Commands;

use App\Models\PushSubscription;
use App\Models\TelegramAccount;
use App\Services\Telegram\TelegramBotClient;
use App\Services\WebPushSender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

class AnnouncePersonalEvents extends Command
{
    protected $signature = 'notifications:announce-personal-events {--send : Отправить объявление}';
    protected $description = 'Разово отправить объявление о личных событиях в Telegram и push';

    private const PUSH = [
        'title' => 'Личные события в OSCalendar',
        'body' => 'Добавляйте личные события в рабочий план. Ближайшие будут видны на дашборде, а все события — в подключённом календаре.',
        'tag' => 'announcement-personal-events',
        'url' => '/workplan',
    ];

    private const TELEGRAM = <<<'HTML'
<b>В OSCalendar появились личные события</b>

Откройте рабочий план на сайте и нажмите <b>«Добавить событие»</b>. Укажите название, дату и время начала и окончания. Место и описание можно добавить по желанию.

События можно редактировать и удалять. Ближайшие видны на дашборде, а в подключённом календаре события появятся при следующем обновлении.

<a href="https://oscalendar.ru/workplan">Открыть рабочий план</a>
HTML;

    public function handle(WebPushSender $push): int
    {
        $telegram = TelegramAccount::with('user.roles', 'user.subscriptionPayments')
            ->where('telegram_id', '>', 0)
            ->whereHas('user', fn ($query) => $query->where('status', 'active')->where('telegram_notifications_enabled', true))
            ->lazyById(100)->filter(fn (TelegramAccount $account) => $account->user?->hasPermission('workplan.view'));
        $devices = PushSubscription::with('user.roles', 'user.subscriptionPayments')
            ->whereHas('user', fn ($query) => $query->where('status', 'active'))
            ->lazyById(100)->filter(fn (PushSubscription $device) => $device->user?->hasPermission('workplan.view'));
        $telegramCount = $telegram->count();
        $deviceCount = $devices->count();
        $this->info("Получатели Telegram: {$telegramCount}. Устройства push: {$deviceCount}.");

        if (! $this->option('send')) {
            $this->line("Push\n".self::PUSH['title']."\n".self::PUSH['body']."\n".self::PUSH['url']."\n");
            $this->line("Telegram\n".strip_tags(self::TELEGRAM)."\n");
            $this->info('Предпросмотр. Для отправки добавьте --send.');

            return self::SUCCESS;
        }
        if ($deviceCount && ! $push->configured()) {
            $this->error('Push-уведомления не настроены.');

            return self::FAILURE;
        }
        $bot = $telegramCount ? app(TelegramBotClient::class) : null;

        $directory = storage_path('app/private/notification-announcements');
        File::ensureDirectoryExists($directory, 0700);
        $journal = fopen($directory.'/personal-events.txt', 'a+');
        if ($journal === false) {
            $this->error('Не удалось открыть журнал отправки.');

            return self::FAILURE;
        }

        try {
            if (! flock($journal, LOCK_EX | LOCK_NB)) {
                $this->error('Эта рассылка уже запущена.');

                return self::FAILURE;
            }
            $history = stream_get_contents($journal, -1, 0);
            if ($history === false || ! preg_match('/\A(?:(?:telegram:[0-9]+|push:[a-f0-9]{64})\n)*\z/', $history)) {
                $this->error('Не удалось прочитать журнал отправки.');

                return self::FAILURE;
            }
            $delivered = array_fill_keys(explode("\n", trim($history)), true);
            $sent = $skipped = $expired = $failed = 0;
            $channels = [
                'telegram' => $bot ? $telegram : [],
                'push' => $deviceCount ? $devices : [],
            ];
            foreach ($channels as $channel => $recipients) {
                foreach ($recipients as $recipient) {
                    $key = $recipient instanceof TelegramAccount
                        ? 'telegram:'.$recipient->telegram_id
                        : 'push:'.$recipient->endpoint_hash;
                    if (isset($delivered[$key])) {
                        $skipped++;
                        continue;
                    }

                    $result = $recipient instanceof TelegramAccount
                        ? $this->sendTelegram($bot, $recipient)
                        : $push->send($recipient, self::PUSH);
                    if ($result === 'expired') {
                        $expired++;
                    } elseif ($result !== 'sent') {
                        $this->warn("Нет подтверждения отправки по каналу {$channel} для записи #{$recipient->id}.");
                        $failed++;
                    } else {
                        $receipt = $key."\n";
                        if (fwrite($journal, $receipt) !== strlen($receipt) || ! fflush($journal) || ! fsync($journal)) {
                            $this->error("Отправка подтверждена для записи #{$recipient->id} ({$channel}), но журнал не сохранился. Рассылка остановлена.");

                            return self::FAILURE;
                        }
                        $delivered[$key] = true;
                        $sent++;
                    }
                }
            }

            $this->info("Отправлено: {$sent}. Уже отправлялось: {$skipped}. Устаревших устройств: {$expired}. Ошибок: {$failed}.");

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } finally {
            fclose($journal);
        }
    }

    private function sendTelegram(TelegramBotClient $bot, TelegramAccount $account): string
    {
        try {
            $messages = $bot->sendMessage($account->telegram_id, self::TELEGRAM);

            return isset($messages[0]['message_id']) ? 'sent' : 'failed';
        } catch (RuntimeException) {
            return 'failed';
        } finally {
            usleep(150_000);
        }
    }
}
