<?php

namespace App\Services\Telegram;

use App\Models\CalendarFeed;
use App\Models\FlightDeferredItem;
use App\Models\FlightSegment;
use App\Models\PortalCredential;
use App\Models\Role;
use App\Models\RosterItem;
use App\Models\RosterChangeEvent;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\AirportDirectory;
use App\Services\MeteoReports;
use App\Services\ParserTaskScheduler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramBotService
{
    private const STATE_DISPLAY_NAME = 'onboarding.display_name';
    private const STATE_PORTAL_LOGIN = 'onboarding.portal_login';
    private const STATE_PORTAL_PASSWORD = 'onboarding.portal_password';
    private const STATE_CHANGE_PASSWORD = 'portal.change_password';
    private const STATE_METEO = 'meteo.airports';

    private $client;

    public function __construct(
        TelegramBotClient $client,
        private ParserTaskScheduler $taskScheduler,
        private RosterChangeNotifier $rosterChangeNotifier,
        private AirportDirectory $airports,
        private MeteoReports $meteo,
    )
    {
        $this->client = $client;
    }

    public function handle(array $update): void
    {
        if (isset($update['callback_query'])) {
            Log::info('Telegram bot handling callback', [
                'telegram_id' => $update['callback_query']['from']['id'] ?? null,
                'chat_id' => $update['callback_query']['message']['chat']['id'] ?? null,
                'callback_data' => $update['callback_query']['data'] ?? null,
            ]);

            $this->handleCallback($update['callback_query']);
            return;
        }

        if (! isset($update['message'])) {
            Log::info('Telegram bot ignored update without message or callback', [
                'update_keys' => array_keys($update),
            ]);

            return;
        }

        $message = $update['message'];
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $from = $message['from'] ?? [];
        $text = trim((string) ($message['text'] ?? ''));

        if ($chatId === 0 || empty($from['id'])) {
            Log::warning('Telegram bot ignored message without chat or sender', [
                'chat_id' => $chatId ?: null,
                'has_from_id' => ! empty($from['id']),
            ]);

            return;
        }

        $account = $this->findOrRegisterTelegramAccount($from);
        $this->syncTelegramProfile($account, $from);

        if ($text === '/start') {
            Log::info('Telegram bot command received', [
                'command' => '/start',
                'chat_id' => $chatId,
                'telegram_id' => $from['id'],
                'user_id' => $account->user_id,
            ]);

            $this->handleStart($chatId, $account);
            return;
        }

        if ($text === '/help') {
            Log::info('Telegram bot command received', [
                'command' => '/help',
                'chat_id' => $chatId,
                'telegram_id' => $from['id'],
                'user_id' => $account->user_id,
            ]);

            $this->sendHelp($chatId, $account);
            return;
        }

        if ($this->handleConversation($chatId, $account, $text, (string) ($message['text'] ?? ''))) {
            return;
        }

        if ($this->canApproveUsers($account) && in_array($text, ['/pending', 'Заявки на доступ'], true)) {
            $this->sendPendingUsers($chatId);
            return;
        }

        if ($this->isAdmin($account) && $this->handleAdminCommand($chatId, $account, $text)) {
            return;
        }

        if (! $this->isActiveUser($account)) {
            Log::info('Telegram bot user is pending approval', [
                'chat_id' => $chatId,
                'telegram_id' => $account->telegram_id,
                'user_id' => $account->user_id,
            ]);

            $this->sendPendingMessage($chatId, $account);
            return;
        }

        $this->handleUserText($chatId, $account, $text);
    }

    private function handleStart(int $chatId, TelegramAccount $account): void
    {
        $account->conversations()->where('state', self::STATE_METEO)->whereNull('expires_at')->update(['expires_at' => now()]);
        if (! $account->user->display_name) {
            Log::info('Telegram onboarding asks display name', [
                'telegram_id' => $account->telegram_id,
                'user_id' => $account->user_id,
            ]);

            $this->setConversation($account, self::STATE_DISPLAY_NAME);
            $this->client->sendMessage($chatId, "Добро пожаловать в oscalendar.\n\nКак к вам обращаться?");
            return;
        }

        if (! $this->hasPortalCredentials($account->user)) {
            Log::info('Telegram onboarding asks portal login', [
                'telegram_id' => $account->telegram_id,
                'user_id' => $account->user_id,
            ]);

            $this->setConversation($account, self::STATE_PORTAL_LOGIN);
            $this->client->sendMessage($chatId, "Отлично, {$this->e($account->user->display_name)}.\n\nВведите логин от личного кабинета.");
            return;
        }

        if (! $this->isActiveUser($account)) {
            Log::info('Telegram start from pending user', [
                'telegram_id' => $account->telegram_id,
                'user_id' => $account->user_id,
            ]);

            $this->sendPendingMessage($chatId, $account);
            return;
        }

        $this->client->sendMessage($chatId, "{$this->e($account->user->display_name)}, добро пожаловать в систему.", [
            'reply_markup' => $this->mainKeyboard($account),
        ]);
    }

    private function handleConversation(int $chatId, TelegramAccount $account, string $text, ?string $rawText = null): bool
    {
        $conversation = $account->activeConversation();

        if (! $conversation) {
            return false;
        }

        if ($conversation->state === self::STATE_METEO) {
            return $this->handleMeteoInput($chatId, $account, $conversation, $text);
        }

        Log::info('Telegram bot handling conversation state', [
            'state' => $conversation->state,
            'telegram_id' => $account->telegram_id,
            'user_id' => $account->user_id,
        ]);

        if ($text === '') {
            $this->client->sendMessage($chatId, 'Пожалуйста, отправьте текстовое значение.');
            return true;
        }

        if ($conversation->state === 'approval.unit') {
            $this->closeConversation($conversation);
            $this->client->sendMessage($chatId, 'Должность и лётный отряд теперь назначаются в личном кабинете. Откройте заявку заново для подтверждения.');
            return true;
        }

        if ($conversation->state === self::STATE_DISPLAY_NAME) {
            $account->user->forceFill(['display_name' => mb_substr($text, 0, 150)])->save();
            $this->setConversation($account, self::STATE_PORTAL_LOGIN);
            $this->client->sendMessage($chatId, "Приятно познакомиться, {$this->e($text)}.\n\nТеперь введите логин от личного кабинета.");
            return true;
        }

        if ($conversation->state === self::STATE_PORTAL_LOGIN) {
            $this->setConversation($account, self::STATE_PORTAL_PASSWORD, ['login' => $text]);
            $this->client->sendMessage($chatId, "Логин принял.\n\nТеперь отправьте пароль от личного кабинета. Я сохраню его только в зашифрованном виде.");
            return true;
        }

        if (in_array($conversation->state, [self::STATE_PORTAL_PASSWORD, self::STATE_CHANGE_PASSWORD], true) && mb_strlen($rawText ?? $text) > 1000) {
            $this->client->sendMessage($chatId, 'Пароль не должен превышать 1000 символов.');
            return true;
        }

        if ($conversation->state === self::STATE_PORTAL_PASSWORD) {
            $payload = $conversation->payload ?: [];
            $this->savePortalCredentials($account->user, $payload['login'] ?? '', $rawText ?? $text);
            $this->closeConversation($conversation);

            if ($this->isActiveUser($account)) {
                $this->client->sendMessage($chatId, 'Готово. Доступ включён, меню открыто.', [
                    'reply_markup' => $this->mainKeyboard($account),
                ]);
                return true;
            }

            $this->notifyApproversAboutPendingUser($account);
            $this->sendPendingMessage($chatId, $account);
            return true;
        }

        if ($conversation->state === self::STATE_CHANGE_PASSWORD) {
            $this->savePortalCredentials($account->user, $this->portalLogin($account->user), $rawText ?? $text);
            $this->closeConversation($conversation);
            $loginNotice = $account->user->login === null && $account->user->role === 'user'
                ? ' Для входа в OSCalendar теперь используйте сохранённый новый пароль. Текущая сессия остаётся открытой.' : '';
            $this->client->sendMessage($chatId, 'Пароль OpenSky сохранён.'.$loginNotice.' Обновление рабочего плана поставлено в очередь; результат входа будет известен после синхронизации.', [
                'reply_markup' => $this->mainKeyboard($account),
            ]);
            return true;
        }

        return false;
    }

    private function handleAdminCommand(int $chatId, TelegramAccount $actor, string $text): bool
    {
        if (preg_match('/^\/(?:approve|adduser)\s+(\d+)$/u', $text, $matches)) {
            $account = TelegramAccount::query()
                ->where('telegram_id', $matches[1])
                ->with('user')
                ->first();

            if (! $account) {
                $user = User::query()->create(['status' => 'pending']);
                $account = TelegramAccount::query()->create([
                    'user_id' => $user->id,
                    'telegram_id' => $matches[1],
                    'is_admin' => false,
                ]);
                $this->client->sendMessage($chatId, 'Пользователь добавлен. После /start бот соберёт имя и данные кабинета.');
                $this->client->sendMessage($chatId, $this->approveUser($actor, $account->id));
                return true;
            }

            if ($account->user->status === 'pending') {
                $this->client->sendMessage($chatId, $this->approveUser($actor, $account->id));
            } else {
                $this->client->sendMessage($chatId, 'Заявка уже обработана. Изменить статус можно в личном кабинете.');
            }
            return true;
        }

        return false;
    }

    private function handleUserText(int $chatId, TelegramAccount $account, string $text): void
    {
        if (in_array($text, ['Список рейсов', 'Ближайшее кольцо', 'Ближайший рейс'], true)
            && ! $account->user->hasPermission('workplan.view')) {
            $this->client->sendMessage($chatId, 'Недостаточно прав.', ['reply_markup' => $this->mainKeyboard($account)]);
            return;
        }
        switch ($text) {
            case 'Метео':
            case 'Метео по полётному заданию':
            case 'Ввести коды аэропортов':
            case 'Назад из метео':
                $this->handleMeteoMenu($chatId, $account, $text);
                return;

            case 'Помощь':
                $this->sendHelp($chatId, $account);
                return;

            case 'Личный кабинет':
                $this->client->sendMessage($chatId, 'Личный кабинет OSCalendar', [
                    'reply_markup' => ['inline_keyboard' => [[[
                        'text' => 'Открыть OSCalendar', 'url' => $this->frontendUrl(),
                    ]]]],
                ]);
                return;

            case 'Подписка':
                $this->sendSubscription($chatId, $account);
                return;

            case 'Список рейсов':
                $this->sendRosterList($chatId, $account);
                return;

            case 'Ближайшее кольцо':
                $this->sendNearestRosterItem($chatId, $account);
                return;

            case 'Ближайший рейс':
                $this->sendNearestFlightSegment($chatId, $account);
                return;

            case 'Сменить пароль':
                $this->setConversation($account, self::STATE_CHANGE_PASSWORD);
                $this->client->sendMessage($chatId, 'Введите актуальный пароль OpenSky.'
                    .($account->user->login === null && $account->user->role === 'user'
                        ? ' После сохранения он также будет использоваться для входа в OSCalendar.' : ''));
                return;

            case 'Мой календарь':
                $this->sendCalendarLink($chatId, $account);
                return;

            case 'Открыть меню':
            case '':
            default:
                $this->client->sendMessage($chatId, 'Меню открыто.', [
                    'reply_markup' => $this->mainKeyboard($account),
                ]);
        }
    }

    private function handleMeteoMenu(int $chatId, TelegramAccount $account, string $text): void
    {
        if ($chatId !== $account->telegram_id) {
            return;
        }
        if ($text === 'Назад из метео' || ! $this->meteo->configured()) {
            $message = $text === 'Назад из метео' ? 'Меню открыто.' : 'Метеосервис пока недоступен.';
            $this->client->sendMessage($chatId, $message, ['reply_markup' => $this->mainKeyboard($account)]);
            return;
        }
        if ($text === 'Метео по полётному заданию') {
            $this->sendAssignmentMeteo($chatId, $account);
            return;
        }

        $keyboard = [];
        if ($account->user->hasPermission('workplan.view')) {
            $keyboard[] = [['text' => 'Метео по полётному заданию']];
        }
        $keyboard[] = [['text' => 'Ввести коды аэропортов'], ['text' => 'Назад из метео']];
        $message = 'Выберите ближайшее полётное задание или введите аэропорты вручную.';
        if ($text === 'Ввести коды аэропортов') {
            $this->setConversation($account, self::STATE_METEO);
            $message = 'Введите до 10 кодов через пробел, например UUEE LED SVX. Названия аэропортов можно разделить запятыми.';
        }
        $this->client->sendMessage($chatId, $message, ['reply_markup' => ['keyboard' => $keyboard, 'resize_keyboard' => true]]);
    }

    private function handleMeteoInput(int $chatId, TelegramAccount $account, $conversation, string $text): bool
    {
        if ($chatId !== $account->telegram_id) {
            return true;
        }
        $mainActions = array_column(array_merge(...$this->mainKeyboard($account)['keyboard']), 'text');
        if (! $this->isActiveUser($account) || $conversation->created_at->lt(now()->subMinutes(10))
            || str_starts_with($text, '/') || in_array($text, $mainActions, true)
            || in_array($text, ['Назад из метео', 'Ввести коды аэропортов', 'Метео по полётному заданию'], true)) {
            $this->closeConversation($conversation);
            return false;
        }
        if ($text === '' || mb_strlen($text) > 400) {
            $this->client->sendMessage($chatId, 'Введите до 10 кодов или названий аэропортов.');
            return true;
        }

        $names = $this->airports->splitInput($text);
        if ($names === [] || count($names) > AirportDirectory::MAX_QUERY_AIRPORTS) {
            $this->client->sendMessage($chatId, 'Укажите от 1 до 10 аэропортов.');
            return true;
        }

        $this->closeConversation($conversation);
        $stops = array_map(fn ($name) => ['label' => $name, 'airport' => $this->airports->find($name)], $names);
        $this->sendMeteo($chatId, $account, $stops);
        return true;
    }

    private function sendAssignmentMeteo(int $chatId, TelegramAccount $account): void
    {
        if (! $account->user->hasPermission('workplan.view')) {
            $this->client->sendMessage($chatId, 'Недостаточно прав для просмотра полётного задания.');
            return;
        }
        $ownSegments = fn ($query) => $query->where('user_id', $account->user_id)->orderBy('starts_at');
        $assignment = RosterItem::query()
            ->where('user_id', $account->user_id)
            ->where('kind', 'flight_ring')
            ->where('is_actual', true)
            ->where('is_removed_from_source', false)
            ->where(fn ($query) => $query->where('starts_at', '>=', now())->orWhereHas('flightSegments',
                fn ($segments) => $segments->where('user_id', $account->user_id)->where('starts_at', '>=', now())))
            ->with(['flightSegments' => $ownSegments])
            ->orderBy('starts_at')
            ->first();

        if ($assignment === null) {
            $this->client->sendMessage($chatId, 'Ближайшее полётное задание пока не найдено.');
            return;
        }

        $stops = $this->airports->routeStops($assignment->route_raw);
        foreach ($assignment->flightSegments as $segment) {
            $route = $segment->route_raw;
            if (! $route) {
                $route = implode(' / ', array_filter([$segment->departure_name, $segment->arrival_name]));
            }
            array_push($stops, ...$this->airports->routeStops($route));
        }

        $this->sendMeteo($chatId, $account, $stops);
    }

    private function sendMeteo(int $chatId, TelegramAccount $account, array $stops): void
    {
        $stations = [];
        $unavailable = [];
        foreach ($stops as ['label' => $label, 'airport' => $airport]) {
            if ($icao = $airport['icao'] ?? null) {
                $stations[$icao] = $airport['name'];
            } else {
                $unavailable[$label] = $airport === null ? 'аэропорт не найден' : 'нет латинского ICAO';
            }
        }

        try {
            $reports = $stations === [] ? [] : $this->meteo->fetch(array_keys($stations));
        } catch (\RuntimeException $exception) {
            $reports = [];
        }
        $receivedAt = now('UTC')->format('d.m.Y H:i');
        $messages = [];
        foreach ($stations as $icao => $name) {
            $report = $reports[$icao] ?? null;
            $messages[] = $icao.' · '.$name."\n".($report === null
                ? 'Не удалось получить сводку.'
                : "Получено {$receivedAt} UTC\n\n".$report);
        }
        foreach ($unavailable as $label => $reason) {
            $messages[] = $label.' — '.$reason.'.';
        }
        if ($messages === []) {
            $messages[] = 'В задании не удалось определить аэропорты.';
        }
        foreach ($messages as $index => $message) {
            $this->client->sendMessage($chatId, $message, [
                'parse_mode' => null,
                'reply_markup' => $index === array_key_last($messages) ? $this->mainKeyboard($account) : null,
            ]);
        }
    }

    private function handleCallback(array $callback): void
    {
        $from = $callback['from'] ?? [];
        $account = $this->findOrRegisterTelegramAccount($from);
        $chatId = (int) ($callback['message']['chat']['id'] ?? $account->telegram_id);
        $data = (string) ($callback['data'] ?? '');

        if (! $this->isActiveUser($account)) {
            if (! empty($callback['id'])) {
                $this->client->answerCallbackQuery($callback['id']);
            }
            $this->sendPendingMessage($chatId, $account);
            return;
        }

        $permission = str_starts_with($data, 'roster.ack:') ? 'history.view'
            : ((str_starts_with($data, 'details.flight:') || str_starts_with($data, 'deferred.')) ? 'workplan.view' : null);
        if ($permission && ! $account->user->hasPermission($permission)) {
            $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Недостаточно прав.');
            return;
        }

        if (preg_match('/^admin\.(approve|classify):(\d+)(?::(pilot|unit-head|senior-leader))?$/', $data, $matches)) {
            if (! $this->canApproveUsers($account)) {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Недостаточно прав.');
                return;
            }

            $pendingAccount = TelegramAccount::query()
                ->whereKey((int) $matches[2])
                ->with('user')
                ->first();
            if (! $pendingAccount || ! $pendingAccount->user || $pendingAccount->user->status !== 'pending') {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Заявка уже обработана.');
                return;
            }

            if ($pendingAccount->user->isAdmin() && ! $this->isAdmin($account)) {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Недостаточно прав.');
                return;
            }
            if ($matches[1] === 'classify') {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Назначение должности доступно только в личном кабинете.');
                return;
            }
            $result = $this->approveUser($account, $pendingAccount->id);
            $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), $result);
            if (! empty($callback['message']['message_id'])) $this->client->removeInlineKeyboard($chatId, (int) $callback['message']['message_id']);
            return;
        }

        if (preg_match('/^roster\.ack:(\d+)$/', $data, $matches)) {
            RosterChangeEvent::expirePastPeriods($account->user_id);
            $event = RosterChangeEvent::query()
                ->whereKey((int) $matches[1])
                ->where('user_id', $account->user_id)
                ->first();
            if (! $event || $event->status === 'superseded') {
                $text = $event && $event->period < now()->utc()->format('Y-m')
                    ? "Период {$event->period} закрыт. Актуальные изменения — в разделе «Хронология изменений»."
                    : 'Этот запрос устарел. Откройте «Хронологию изменений» в личном кабинете.';
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), $text);
                return;
            }
            if ($event->status === 'acknowledged') {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Изменения уже подтверждены.');
                return;
            }
            if ($event->status === 'acknowledgement_requested') {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Подтверждение уже выполняется.');
                return;
            }

            $task = $this->taskScheduler->scheduleRosterAcknowledgement($event);
            if (! $task) {
                $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Состояние изменений уже обновилось.');
                return;
            }
            $event->refresh();
            // Button cleanup is retried by telegram:notify-roster.
            $this->client->answerCallbackQuery((string) ($callback['id'] ?? ''), 'Подтверждение поставлено в очередь.');
            $this->client->sendMessage($chatId, 'Подтверждаем ознакомление с изменениями…');
            return;
        }

        if (! empty($callback['id'])) {
            $this->client->answerCallbackQuery($callback['id']);
        }

        if (preg_match('/^details\.flight:(\d+)$/', $data, $matches)) {
            $this->sendFlightDetails($chatId, $account, (int) $matches[1]);
            return;
        }

        if (preg_match('/^deferred\.(mel|defects):(\d+)$/', $data, $matches)) {
            $this->sendDeferredDetails($chatId, $account, (int) $matches[2], $matches[1]);
        }
    }

    private function approveUser(TelegramAccount $account, int $targetId): string
    {
        $targetAccount = TelegramAccount::with('user')->find($targetId);
        if (! $targetAccount) return 'Заявка уже обработана.';
        $result = DB::transaction(function () use ($account, $targetAccount) {
            Role::lockAdministration();
            $actor = $account->fresh('user.roles');
            $target = User::with('roles')->lockForUpdate()->find($targetAccount->user_id);
            if (! $actor || ! $this->canApproveUsers($actor)
                || ($target?->isAdmin() && ! $this->isAdmin($actor))) return 'Недостаточно прав.';
            if (! $target || $target->status !== 'pending') return 'Заявка уже обработана.';
            $target->forceFill(['status' => 'active'])->save();
            return null;
        });
        if ($result !== null) return $result;
        $this->notifyApproved($targetAccount->user->fresh());
        return 'Пользователь одобрен.';
    }

    public function notifyApproved(User $user): void
    {
        foreach ($user->telegramAccounts()->with('user.roles')->get() as $account) {
            if (! $this->isActiveUser($account)) continue;
            $this->client->sendMessage((int) $account->telegram_id, 'Доступ одобрен. Можно пользоваться меню.', [
                'reply_markup' => $this->mainKeyboard($account),
            ]);
            $this->sendHelp((int) $account->telegram_id, $account);
        }
    }

    private function sendRosterList(int $chatId, TelegramAccount $account): void
    {
        $items = RosterItem::query()
            ->where('user_id', $account->user_id)
            ->where('is_actual', true)
            ->where('is_removed_from_source', false)
            ->whereBetween('starts_at', [now()->subDays(7), now()->addDays(7)])
            ->orderBy('starts_at')
            ->limit(30)
            ->get();

        if ($items->isEmpty()) {
            $this->client->sendMessage($chatId, 'На неделю до/после актуальных элементов плана пока нет.');
            return;
        }

        foreach ($items as $item) {
            $buttons = [];
            if ($item->flightSegments()->exists()) {
                $buttons = [[['text' => 'Подробнее', 'callback_data' => 'details.flight:'.$item->id]]];
            }

            $this->client->sendMessage($chatId, $this->formatRosterItem($item), [
                'reply_markup' => $buttons ? ['inline_keyboard' => $buttons] : null,
            ]);
        }

        $this->client->sendMessage($chatId, 'Готово.', ['reply_markup' => $this->mainKeyboard($account)]);
    }

    private function sendNearestRosterItem(int $chatId, TelegramAccount $account): void
    {
        $item = RosterItem::query()
            ->where('user_id', $account->user_id)
            ->where('is_actual', true)
            ->where('is_removed_from_source', false)
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->first();

        if (! $item) {
            $this->client->sendMessage($chatId, 'Ближайшее кольцо или элемент плана пока не найден.');
            return;
        }

        $this->client->sendMessage($chatId, $this->formatRosterItem($item), [
            'reply_markup' => $item->flightSegments()->exists()
                ? ['inline_keyboard' => [[['text' => 'Подробнее', 'callback_data' => 'details.flight:'.$item->id]]]]
                : $this->mainKeyboard($account),
        ]);
    }

    private function sendNearestFlightSegment(int $chatId, TelegramAccount $account): void
    {
        $segment = FlightSegment::query()
            ->where('user_id', $account->user_id)
            ->withActualRosterItem()
            ->where('starts_at', '>=', now())
            ->with(['crewMembers', 'deferredItems'])
            ->orderBy('starts_at')
            ->first();

        if (! $segment) {
            $this->client->sendMessage($chatId, 'Ближайший рейс пока не найден.');
            return;
        }

        $keyboard = $this->flightDeferredKeyboard($segment);
        $this->client->sendMessage($chatId, $this->formatFlightSegment($segment), [
            'reply_markup' => $keyboard ?: $this->mainKeyboard($account),
        ]);
    }

    private function sendFlightDetails(int $chatId, TelegramAccount $account, int $rosterItemId): void
    {
        $segments = FlightSegment::query()
            ->where('user_id', $account->user_id)
            ->withActualRosterItem()
            ->where('roster_item_id', $rosterItemId)
            ->with(['crewMembers', 'deferredItems'])
            ->orderBy('starts_at')
            ->get();

        if ($segments->isEmpty()) {
            $this->client->sendMessage($chatId, 'Детали рейсов для этого элемента плана пока не найдены.');
            return;
        }

        foreach ($segments as $segment) {
            $this->client->sendMessage($chatId, $this->formatFlightSegment($segment), [
                'reply_markup' => $this->flightDeferredKeyboard($segment),
            ]);
        }
    }

    private function sendDeferredDetails(
        int $chatId,
        TelegramAccount $account,
        int $flightSegmentId,
        string $group
    ): void
    {
        $segment = FlightSegment::query()
            ->whereKey($flightSegmentId)
            ->where('user_id', $account->user_id)
            ->withActualRosterItem()
            ->with('deferredItems')
            ->first();

        if (! $segment) {
            $this->client->sendMessage($chatId, 'Данные рейса не найдены.');
            return;
        }

        $items = $this->deferredItemsForGroup($segment, $group);
        if ($items->isEmpty()) {
            $this->client->sendMessage($chatId, 'Записей этого типа для рейса нет.');
            return;
        }

        $lines = [
            '<b>'.$this->deferredGroupTitle($group).' — рейс '.$this->e($segment->flight_number ?: 'без номера').'</b>',
        ];

        foreach ($items->values() as $index => $item) {
            $lines[] = '';
            $lines = array_merge($lines, $this->formatDeferredItem($item, $index + 1));
        }

        $this->client->sendMessage($chatId, implode("\n", $lines));
    }

    private function sendCalendarLink(int $chatId, TelegramAccount $account): void
    {
        if (! $account->user->hasFullAccess()) {
            $this->client->sendMessage($chatId, 'Календарь доступен в полной версии. Информация о подписке — в личном кабинете.');
            return;
        }
        $feed = CalendarFeed::query()->firstOrCreate(
            ['user_id' => $account->user_id, 'is_active' => true],
            [
                'token' => Str::random(80),
                'name' => 'Personal',
                'include_crew' => false,
                'include_phones' => false,
                'include_deferred' => false,
            ]
        );

        $url = rtrim((string) config('app.url'), '/').'/api/calendar/'.$feed->token.'.ics';

        $this->client->sendMessage($chatId, "Ваша приватная ссылка календаря:\n".$this->e($url));
    }

    private function sendPendingUsers(int $chatId): void
    {
        $accounts = TelegramAccount::query()
            ->with('user')
            ->whereHas('user', function ($query) {
                $query->where('status', 'pending')
                    ->whereDoesntHave('roles', fn ($roles) => $roles->where('key', 'administrator'));
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        if ($accounts->isEmpty()) {
            $this->client->sendMessage($chatId, 'Новых заявок нет.');
            return;
        }

        foreach ($accounts as $account) {
            $this->sendPendingApprovalRequest($chatId, $account);
        }
    }

    private function notifyApproversAboutPendingUser(TelegramAccount $pendingAccount): void
    {
        $accounts = TelegramAccount::query()
            ->with('user.roles')
            ->whereHas('user', function ($query) {
                $query->where('status', 'active');
            })
            ->get();

        foreach ($accounts as $account) {
            if ($this->canApproveUsers($account)) {
                $this->sendPendingApprovalRequest((int) $account->telegram_id, $pendingAccount);
            }
        }
    }

    private function sendPendingApprovalRequest(int $chatId, TelegramAccount $pendingAccount): void
    {
        $personnelNumber = $this->portalLogin($pendingAccount->user);
        $this->client->sendMessage(
            $chatId,
            sprintf(
                "Новая заявка на доступ:\n%s\nТабельный номер: <code>%s</code>",
                $this->e($pendingAccount->user->display_name ?: 'Без имени'),
                $this->e($personnelNumber ?: 'не указан')
            ),
            [
                'reply_markup' => [
                    'inline_keyboard' => [[[
                        'text' => 'Одобрить',
                        'callback_data' => 'admin.approve:'.$pendingAccount->id,
                    ]]],
                ],
            ]
        );
    }

    private function sendHelp(int $chatId, TelegramAccount $account): void
    {
        $text = "<b>Добро пожаловать в OSCalendar!</b>\n\n"
            ."OSCalendar помогает следить за рабочим планом и его изменениями.\n\n"
            ."<b>Как войти в личный кабинет</b>\n"
            .($account->user->login
                ? "Используйте отдельный логин и пароль OSCalendar, выданные для вашего аккаунта.\n\n"
                : "Используйте логин и пароль рабочего портала, которые вы указали при регистрации в боте. Отдельную учётную запись создавать не нужно.\n\n")
            ."<b>В боте</b>\nСмотрите рабочий план кнопками «Список рейсов», «Ближайшее кольцо» и «Ближайший рейс», получайте уведомления об изменениях.\n\n"
            ."<b>В личном кабинете</b>\nСмотрите план и историю изменений. В профиле настраивайте Telegram и push, подключайте календарь и оформляйте подписку. Push включаются отдельно на каждом устройстве.\n\n"
            ."Рабочий план появится после одобрения доступа и первой успешной синхронизации.\n\n"
            ."<b>Подписка</b>\nОдобрение аккаунта не включает платную подписку. Базовая открывает полный функционал без таблиц отчётов; расширенная дополнительно включает AirFASE, RRJ-Express и Зелёную зону.\n"
            ."Кнопка «Подписка» показывает тариф и срок действия. Оформить или продлить подписку можно в профиле через ЮKassa.\n\n"
            ."Команды:\n/start - открыть бота\n/help - эта инструкция\n";

        if ($this->canApproveUsers($account)) {
            $text .= "\nЗаявки:\n/pending - заявки на доступ (подтверждение кнопкой «Одобрить»)\n";
        }
        if ($this->isAdmin($account)) {
            $text .= "\nАдмин:\n/approve TG_ID - одобрить пользователя\n/adduser TG_ID - заранее добавить пользователя";
        }

        $url = $this->frontendUrl();
        $this->client->sendMessage($chatId, $text, [
            'reply_markup' => ['inline_keyboard' => [
                [['text' => 'Открыть личный кабинет', 'url' => $url]],
                [['text' => 'Подписка', 'url' => $url.'/profile#subscription']],
            ]],
        ]);
    }

    private function sendSubscription(int $chatId, TelegramAccount $account): void
    {
        $subscription = $account->user->subscriptionSummary();
        $action = null;
        if ($subscription['status'] === 'included') {
            $text = 'Расширенный доступ включён бессрочно.';
        } elseif ($subscription['paid_until'] !== null) {
            $tier = $subscription['tier'] === 'extended' ? 'Расширенная' : 'Базовая';
            $until = Carbon::parse($subscription['paid_until'], 'UTC');
            $text = "{$tier} подписка действует по {$until->format('d.m.Y')} включительно.";
            if ($until->lt(now('UTC')->startOfDay()->addMonthsNoOverflow(3))) {
                $action = 'Продлить подписку';
            }
        } else {
            $text = 'Активной подписки нет.';
            $action = 'Оформить подписку';
        }

        $this->client->sendMessage($chatId, $text, $action === null ? [] : [
            'reply_markup' => ['inline_keyboard' => [[[
                'text' => $action, 'url' => $this->frontendUrl().'/profile#subscription',
            ]]]],
        ]);
    }

    private function frontendUrl(): string
    {
        return rtrim((string) (config('yookassa.frontend_url') ?: config('app.url')), '/');
    }

    private function sendPendingMessage(int $chatId, TelegramAccount $account): void
    {
        $this->client->sendMessage(
            $chatId,
            "Заявка сохранена и ждёт подтверждения.\nВаш Telegram ID: <code>{$account->telegram_id}</code>"
        );
    }

    private function formatRosterItem(RosterItem $item): string
    {
        return implode("\n", array_filter([
            '<b>'.$this->e($item->title ?: $item->kind).'</b>',
            'Дата и время: '.$this->formatDate($item->starts_at).' UTC',
            $item->flight_numbers_raw ? 'Рейс: '.$this->e($item->flight_numbers_raw) : null,
            $item->route_raw ? 'Маршрут: '.$this->e($item->route_raw) : null,
            $item->aircraft_type_raw ? 'Тип ВС: '.$this->e($item->aircraft_type_raw) : null,
            $item->boards_raw ? 'Борт: '.$this->e($item->boards_raw) : null,
        ]));
    }

    private function formatFlightSegment(FlightSegment $segment): string
    {
        $lines = array_filter([
            '<b>Рейс '.$this->e($segment->flight_number ?: 'без номера').'</b>',
            $segment->route_raw ? 'Маршрут: '.$this->e($segment->route_raw) : null,
            'Вылет: '.$this->formatDate($segment->starts_at).' UTC',
            $segment->ends_at ? 'Прилёт: '.$this->formatDate($segment->ends_at).' UTC' : null,
            $segment->aircraft_type ? 'Тип ВС: '.$this->e($segment->aircraft_type) : null,
            $segment->board ? 'Борт: <a href="https://www.flightradar24.com/data/aircraft/ra-'.$this->e($segment->board).'">'.$this->e($segment->board).'</a>' : null,
            $segment->purpose ? 'Цель: '.$this->e($segment->purpose) : null,
            $segment->parking_minutes ? 'Остановка: '.$this->formatParking((int) $segment->parking_minutes) : null,
            $segment->open_doc_url ? '<a href="'.$this->e($segment->open_doc_url).'">Просмотреть задание</a>' : null,
            $segment->download_doc_url ? '<a href="'.$this->e($segment->download_doc_url).'">Скачать задание</a>' : null,
            $segment->ofp_url ? '<a href="'.$this->e($segment->ofp_url).'">Скачать OFP</a>' : null,
        ]);

        if ($segment->crewMembers->isNotEmpty()) {
            $lines[] = "\n<b>Экипаж:</b>";
            foreach ($segment->crewMembers as $index => $crew) {
                $lines[] = ($index + 1).') '.$this->e(trim(($crew->role ?: '').' '.$crew->full_name));
                foreach ($crew->phones ?? [] as $phone) {
                    $lines[] = $this->e($phone);
                }
            }
        }

        foreach (['mel', 'defects'] as $group) {
            $warnings = $this->deferredItemsForGroup($segment, $group)
                ->where('is_warning', true)
                ->values();

            if ($warnings->isEmpty()) {
                continue;
            }

            $lines[] = "\n<b>⚠️ ".$this->deferredGroupTitle($group).':</b>';
            foreach ($warnings as $index => $item) {
                if ($index > 0) {
                    $lines[] = '';
                }
                $lines[] = ($index + 1).') '.$this->e($item->title ?: 'Без описания');
                if ($item->work_order) {
                    $lines[] = 'W/O: '.$this->e($item->work_order);
                }
                if ($date = $this->deferredDate($item)) {
                    $lines[] = 'Date: '.$this->e($date);
                }
            }
        }

        return implode("\n", $lines);
    }

    private function flightDeferredKeyboard(FlightSegment $segment): ?array
    {
        $rows = [];
        $melCount = $this->deferredItemsForGroup($segment, 'mel')->count();
        $defectsCount = $this->deferredItemsForGroup($segment, 'defects')->count();

        if ($melCount > 0) {
            $rows[] = [[
                'text' => 'Все MEL ('.$melCount.')',
                'callback_data' => 'deferred.mel:'.$segment->id,
            ]];
        }
        if ($defectsCount > 0) {
            $rows[] = [[
                'text' => 'Все DEFERRED DEFECTS ('.$defectsCount.')',
                'callback_data' => 'deferred.defects:'.$segment->id,
            ]];
        }

        return $rows === [] ? null : ['inline_keyboard' => $rows];
    }

    private function deferredItemsForGroup(FlightSegment $segment, string $group)
    {
        return $segment->deferredItems->filter(function (FlightDeferredItem $item) use ($group) {
            $name = mb_strtoupper((string) $item->group_name);

            return $group === 'mel'
                ? str_contains($name, 'MEL')
                : str_contains($name, 'DEFECT');
        });
    }

    private function deferredGroupTitle(string $group): string
    {
        return $group === 'mel' ? 'DEFERRED ITEMS ACCORDING MEL' : 'DEFERRED DEFECTS';
    }

    private function formatDeferredItem(FlightDeferredItem $item, int $number): array
    {
        $lines = [
            '<b>'.$number.'. '.$this->e($item->title ?: 'Без описания').'</b>',
        ];

        if ($item->is_warning) {
            $lines[] = '⚠️ Требует внимания';
        }

        $fields = [
            'W/O' => $item->work_order,
            'Date' => $this->deferredDate($item),
            'MEL' => $item->mel,
            'ATA' => $item->ata,
            'TAH' => $item->tah,
            'TAC' => $item->tac,
        ];

        foreach ($fields as $label => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = $label.': '.$this->e((string) $value);
            }
        }

        $knownFields = ['WO', 'WORKORDER', 'DATE', 'MEL', 'ATA', 'DESCRIPTION', 'DEFECT', 'TAH', 'TAC'];
        foreach ($item->raw_data ?? [] as $label => $value) {
            $normalizedLabel = mb_strtoupper(preg_replace('/[^\pL\pN]/u', '', (string) $label));
            if (in_array($normalizedLabel, $knownFields, true) || $value === null || $value === '') {
                continue;
            }
            $lines[] = $this->e((string) $label).': '.$this->e(is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return $lines;
    }

    private function deferredDate(FlightDeferredItem $item): ?string
    {
        foreach ($item->raw_data ?? [] as $label => $value) {
            if (mb_strtoupper(trim((string) $label)) === 'DATE' && $value !== null && $value !== '') {
                return (string) $value;
            }
        }

        $parts = [];
        if ($item->issued_at) {
            $parts[] = 'Iss: '.$item->issued_at->utc()->format('d.m.Y');
        }
        if ($item->due_at) {
            $parts[] = 'Due: '.$item->due_at->utc()->format('d.m.Y');
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    private function mainKeyboard(TelegramAccount $account): array
    {
        $keyboard = [];
        if ($account->user->hasPermission('workplan.view')) {
            $keyboard[] = [['text' => 'Список рейсов']];
            $keyboard[] = [['text' => 'Ближайшее кольцо'], ['text' => 'Ближайший рейс']];
        }
        $keyboard[] = [['text' => 'Мой календарь'], ['text' => 'Сменить пароль']];
        $profileButton = ['text' => 'Личный кабинет'];
        $url = $this->frontendUrl();
        if (str_starts_with($url, 'https://')) {
            $profileButton['web_app'] = ['url' => $url];
        }
        $keyboard[] = [$profileButton, ['text' => 'Подписка']];
        if ($this->meteo->configured()) {
            $keyboard[] = [['text' => 'Метео']];
        }
        $keyboard[] = [['text' => 'Помощь']];

        if ($this->canApproveUsers($account)) {
            $keyboard[] = [['text' => 'Заявки на доступ']];
        }

        return [
            'keyboard' => $keyboard,
            'one_time_keyboard' => false,
            'resize_keyboard' => true,
        ];
    }

    private function findOrRegisterTelegramAccount(array $from): TelegramAccount
    {
        $telegramId = (int) $from['id'];
        $account = TelegramAccount::query()->where('telegram_id', $telegramId)->with('user')->first();

        if ($account) {
            return $account;
        }

        $user = User::query()->create([
            'display_name' => null,
            'status' => 'pending',
        ]);

        return TelegramAccount::query()->create([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
            'username' => $from['username'] ?? null,
            'first_name' => $from['first_name'] ?? null,
            'last_name' => $from['last_name'] ?? null,
            'is_admin' => false,
        ])->load('user');
    }

    private function syncTelegramProfile(TelegramAccount $account, array $from): void
    {
        $account->forceFill([
            'username' => $from['username'] ?? $account->username,
            'first_name' => $from['first_name'] ?? $account->first_name,
            'last_name' => $from['last_name'] ?? $account->last_name,
        ])->save();
    }

    private function hasPortalCredentials(User $user): bool
    {
        return PortalCredential::query()
            ->where('user_id', $user->id)
            ->where('portal', 'rossiya_edu')
            ->exists();
    }

    private function savePortalCredentials(User $user, string $login, string $password): void
    {
        app(\App\Services\PortalCredentialUpdater::class)->save($user, $login, $password);
    }

    private function portalLogin(User $user): string
    {
        return (string) PortalCredential::query()
            ->where('user_id', $user->id)
            ->where('portal', 'rossiya_edu')
            ->value('login');
    }

    private function setConversation(TelegramAccount $account, string $state, array $payload = []): void
    {
        $account->conversations()->whereNull('expires_at')->update(['expires_at' => now()]);
        $account->conversations()->create([
            'state' => $state,
            'payload' => $payload,
        ]);
    }

    private function closeConversation($conversation): void
    {
        $conversation->forceFill(['expires_at' => now()])->save();
    }

    private function isAdmin(TelegramAccount $account): bool
    {
        return $this->isActiveUser($account) && $account->user->isAdmin();
    }

    private function canApproveUsers(TelegramAccount $account): bool
    {
        return $account->user?->hasPermission('users.view') && $account->user->hasPermission('users.manage');
    }

    private function isActiveUser(TelegramAccount $account): bool
    {
        return $account->user && $account->user->status === 'active';
    }

    private function formatDate($value): string
    {
        return Carbon::parse($value)->utc()->format('d.m.Y H:i');
    }

    private function formatParking(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' мин.';
        }

        return intdiv($minutes, 60).' ч. '.($minutes % 60).' мин.';
    }

    private function e(?string $value): string
    {
        return e((string) $value);
    }
}
