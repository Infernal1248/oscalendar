# oscalendar

Laravel backend for parser sync, Telegram bot state, and private calendar feeds.

## Единые права кабинета и бота

Telegram проверяет `workplan.view` для расписания, деталей рейсов и старых inline-кнопок,
а `history.view` — для ознакомления и новых уведомлений об изменениях. Отзыв прав не удаляет
ранее доставленные сообщения. Пункты расписания в меню показываются только при наличии права.
Администратор в обоих интерфейсах определяется ролью `administrator`, не `telegram_accounts.is_admin`.
Перед выкладкой проверьте роли прежних Telegram-администраторов: один старый флаг больше не даёт прав.
При необходимости `php artisan telegram:make-admin TELEGRAM_ID` назначает общую роль администратора
(включая права в кабинете). Автоматического переноса прав со старого флага нет; миграции не нужны.
При переходе `pending → active` в кабинете Telegram-уведомление отправляется после фиксации транзакции.
Повторное сохранение активного пользователя не отправляет его повторно. Ошибка Telegram не отменяет
одобрение и записывается в лог; отдельная очередь повторной доставки не добавлена.

## Подписка (ручной учёт оплат)

Администратор в личном кабинете открывает **Пользователи → Действия → Добавить оплату** и вносит подтверждённую
оплату: сумму в рублях, дату оплаты без времени и срок 30/90/180/365 дней. Можно добавить
комментарий. Начало доступа — указанная дата оплаты; при продлении — следующий день после
последнего неотменённого оплаченного периода, если он позже даты оплаты. Финальная дата —
дата начала плюс выбранное число дней, обе даты включены полностью. Например, 17.09.2026
+ 365 дней — доступ по 17.09.2027 включительно. Границы суток считаются в UTC.
API возвращает дату оплаты и даты периода как `YYYY-MM-DD`; `extension_from` — следующий
день после последней оплаченной даты. У ранее внесённых записей учитываются те же даты,
но время начала/окончания внутри дня больше не ограничивает доступ. Миграция не требуется.
Повтор запроса с тем же `request_id` не начисляет срок дважды.

В меню **Действия → История оплат** ошибочную запись можно отменить с причиной. История, автор и причина сохраняются;
остальные оплаченные периоды **не сдвигаются**. Отмена записи не возвращает деньги.
Полномочий «Управление пользователями» недостаточно для внесения и отмены оплат — нужен администратор.
Ручные записи (`source=manual`), включая бесплатный премиум, видны только в истории администратора.
Пользовательская история исключает их на уровне API; срок и статус подписки по-прежнему учитывают эти записи.

Без подписки доступны актуальный рабочий план и подтверждение ознакомления. Подписка открывает
календарную ленту, подробности истории изменений и чтение трёх отчётов, но **не выдаёт роли**
и не расширяет область доступных строк. Импорт сохраняет отдельную проверку роли и не требует
подписки. Администратор имеет полный доступ без оплаты. Telegram-уведомления и сведения о рейсах
не изменены; команда календаря и ранее выданные ICS-ссылки проверяют действующий доступ.
Календарное приложение может сохранить старые события после окончания подписки — это его локальный кэш.
Исключение: подробности изменений со статусом `pending` доступны без подписки для ознакомления.

Пробного срока нет. Старым пользователям автоматически ничего не начисляется.
Закрытые отчёты/фильтры возвращают HTTP 402, календарь — 403, история (кроме `pending`) возвращается с пустым `changes`,
а `/account` не выдаёт закрытую календарную ссылку. Фронт показывает только вымышленные примеры.
Платёжный шлюз пока отсутствует: кнопка оплаты ведёт на заглушку без реквизитов и контактов.
Цены не заданы. Запись оплаты создаётся только администратором, не при посещении заглушки.

### Выкладка подписки

1. Сделайте резервную копию БД. Обновляйте бэкенд и фронт вместе в окно обслуживания.
2. После загрузки бэкенда выполните из его каталога:

   ```bash
   /opt/php/8.4/bin/php artisan migrate --force
   /opt/php/8.4/bin/php artisan route:clear
   ```

3. Соберите фронт командой `VITE_API_URL=/api npm run build -- --base=/`, загрузите содержимое
   `dist` в `public`, сохранив Laravel `index.php` и `.htaccess`. Парсеры обновлять не нужно.
4. До открытия сервиса внесите уже оплаченные периоды через административную форму.
   Иначе у всех обычных пользователей будет базовая версия, а старые ICS-ссылки перестанут обновляться.

Проверки: `php artisan test --filter=SubscriptionTest`. Тесты используют SQLite в памяти,
не обращаются к платёжным системам и не отправляют сообщения в настоящий Telegram.

## OSCalendar Monitor (отдельный технический Telegram-бот)

Работает в этом Laravel-приложении на хостинге. Команды, ответы и автоматические
уведомления проходят через `https://tg.volodimir-k.su:9443` (bot-hub), как у пользовательского
бота, но с отдельным токеном. Он только читает состояние системы: команд изменения
расписаний, перезапуска VM или выполнения shell-команд нет. Фронтенд обновлять не требуется.

### Включение на REG.RU

1. Загрузите бэкенд, выполните миграции, сбросьте маршруты и обновите конфигурацию:

   ```bash
   /opt/php/8.4/bin/php artisan migrate --force
   /opt/php/8.4/bin/php artisan route:clear
   /opt/php/8.4/bin/php artisan config:cache
   ```

2. Заполните `.env` на хостинге (не коммитьте токены):

   ```dotenv
   APP_URL=https://oscalendar.ru
   TELEGRAM_API_BASE_URL=https://tg.volodimir-k.su:9443
   MONITOR_BOT_TOKEN=токен_отдельного_технического_бота
   MONITOR_ADMIN_IDS=ваш_числовой_Telegram_ID
   MONITOR_NODE_IDS=
   MONITOR_OFFLINE_SECONDS=300
   MONITOR_QUEUE_DELAY_MINUTES=15
   MONITOR_STALE_SYNC_MINUTES=180
   ```

   Токен должен отличаться от `TELEGRAM_BOT_TOKEN`. Общий секрет старого polling-моста,
   `MONITOR_BRIDGE_NAME`, `MONITOR_BRIDGE_SECRET` и `MONITOR_WEBHOOK_SECRET` больше не
   используются. Входящий запрос проверяется по `X-Bot-Hub-Secret`, вычисленному из
   собственного токена бота. Чужие пользователи и групповые чаты по-прежнему игнорируются.
   После изменения `.env` повторите `config:cache`.

3. На VPS с установленным bot-hub зарегистрируйте отдельного технического бота:

   ```bash
   bot-hubctl add oscalendar-monitor --callback https://oscalendar.ru/api/telegram/monitor/webhook
   ```

   В скрытом запросе укажите `MONITOR_BOT_TOKEN`. Команда проверит защищённый
   `GET /api/telegram/monitor/webhook?hub_check=1` и сама зарегистрирует Telegram webhook.
   После регистрации на хостинге выполните:

   ```bash
   /opt/php/8.4/bin/php artisan monitor:setup
   ```

   Команда задаёт меню через bot-hub. Она больше не удаляет и не регистрирует webhook;
   `monitor:webhook` оставлен как псевдоним с тем же поведением. Администраторы должны
   открыть технического бота и нажать Start. При переходе со старого polling-моста уберите
   из него только запись этого бота: одновременно опрашивать его через `getUpdates` нельзя.
   Остальные боты моста не затрагиваются. Общая инструкция перехода — в разделе Telegram bot.

4. Обновите код на **каждой** VM парсера. В её `.env`:

   ```dotenv
   MONITOR_HEARTBEAT_ENABLED=true
   LOCKED_BY_PREFIX=parser-vm-1
   PARSER_VERSION=идентификатор_релиза_или_git_SHA
   ```

   У каждой VM своё имя. Перезапустите supervisor привычным способом. Он отправляет
   heartbeat раз в 60 секунд, даже без задач. Новых токенов для VM не нужно: используется
   существующий `INTERNAL_API_TOKEN`. Сначала обновляйте бэкенд, затем включайте heartbeat.

5. Для автоматических уведомлений добавьте в планировщике хостинга запуск **каждую минуту**:

   ```bash
   cd /полный/путь/к/oscalendar && /opt/php/8.4/bin/php artisan schedule:run
   ```

   Замените путь на фактический каталог с `artisan`. Если `schedule:run` уже запускается
   каждую минуту, вторую запись добавлять не нужно. Для проверки вручную:

   ```bash
   /opt/php/8.4/bin/php artisan monitor:check
   ```

   `monitor:check` и `push:send` выполняются внутри процесса `schedule:run`,
   без двух дополнительных загрузок PHP/Laravel каждую минуту. Частота проверок
   и отдельные блокировки от параллельного выполнения сохранены. Ошибка одной
   проверки регистрируется планировщиком и не отменяет следующую. Telegram-рассылка
   и напоминания о допусках по-прежнему работают в отдельных фоновых процессах,
   чтобы ожидание внешних сервисов не задерживало остальные задачи.

   Для установки этой оптимизации достаточно обновить код бэкенда; существующая
   запись cron остаётся прежней, миграции и перезапуск парсеров не требуются.
   Сравнить CPU до и после обновления можно командой
   `/usr/bin/time -p /opt/php/8.4/bin/php artisan schedule:run` несколько раз
   в сопоставимые минуты (без запуска часовой очистки и пятиминутных напоминаний).
   Это реальный запуск задач, который может отправлять ожидающие уведомления.
   Учитывайте сумму `user + sys`; фоновые процессы не полностью входят в замер.

### Нагрузка, история и сводки администратора

В `@OSCalendarMonitorBot` доступны дополнительные команды и кнопки:

- `/load` / «Нагрузка» — измеренное процессорное время PHP за последний полный
  час, количество HTTP/CLI-выполнений, CPU на одно выполнение, средняя/максимальная
  длительность, HTTP 4xx/5xx, ошибки и предупреждения логов, пик памяти одного
  выполнения и доступное место на файловой системе storage;
- `/summary` / «Сводка» — последние **12 часов**: результаты синхронизаций по типам,
  последние ID сбоев, доступность VM, занятость слотов, задержки очереди,
  истёкшие блокировки, устаревшие рабочие планы и задержки Telegram-уведомлений;
- `/status` дополнительно показывает последнюю отметку прохода `monitor:check`
  и количество Telegram-событий, ожидающих отправки дольше заданного порога.

Автоматические сводки приходят **в 08:00 и 20:00 по Красноярску (UTC+7)**.
Утренняя охватывает 20:00–08:00, вечерняя — 08:00–20:00. Нагрузка в сводке
разбита на двухчасовые отрезки. Сравнение с предыдущим равным периодом появляется
при достаточном покрытии обоих периодов; дополнительно смотрите CPU на выполнение,
поскольку снижение общего CPU может быть вызвано уменьшением числа запросов.
История не восстанавливается задним числом: первая сводка после установки будет
неполной. Пробелы наблюдения явно обозначаются и не считаются исправной работой.

Настройки бэкенда (значения по умолчанию):

```dotenv
MONITOR_METRICS_ENABLED=true
MONITOR_SUMMARY_ENABLED=true
MONITOR_SUMMARY_TIMES=08:00,20:00
MONITOR_CRON_STALE_SECONDS=300
MONITOR_NOTIFICATION_DELAY_MINUTES=10
```

Для одной сводки оставьте `MONITOR_SUMMARY_TIMES=08:00`; окно всё равно составит
12 часов. Для отключения только рассылки используйте `MONITOR_SUMMARY_ENABLED=false`.
Для ожидаемых VM задайте `MONITOR_NODE_IDS`: без списка монитор видит только
когда-либо зарегистрированные узлы и не может заметить отсутствующую новую VM.

Резервные машины, которые включаются редко, перечислите отдельно в `.env` бэкенда:

```dotenv
MONITOR_RESERVE_NODE_IDS=parser-reserve-5-mac
```

Можно указать несколько ID через запятую. Резерв полностью скрыт из `/parsers`,
`/status` и сводок — как при отключении, так и во время работы. Его слоты не
включаются в отображаемые показатели занятости основных VM. Отсутствие heartbeat
резерва не вызывает аварий и не считается простоем в сводке. Heartbeat и выполнение
задач продолжают работать как обычно; внутренний health API сохраняет счётчики резерва. Отказ всех
основных VM по-прежнему вызывает предупреждение, даже если резерв включён.
Старые индивидуальные аварии переклассифицированного узла снимаются без ложного
сообщения о восстановлении. Для снимков до появления поля роли используется
текущая настройка; новые снимки сохраняют роль, действовавшую на момент сбора.
Узел из текущего списка резерва скрывается и в ранее собранных снимках.
После изменения выполните `php artisan config:cache`. Миграции и изменения на
машинах парсеров не нужны. Эта настройка влияет только на мониторинг, не на
выдачу заданий или расписание парсинга.

Сбор выполняется существующим `monitor:check` внутри `schedule:run`, без нового
cron или дополнительных процессов Laravel. Он сохраняет один снимок в минуту.
Проверка срока отправки сводки выполняется в конце того же процесса, после push,
чтобы отправка отчёта не задерживала обычные проверки и уведомления.
HTTP и CLI учитываются при завершении процесса через разницу `getrusage()`
(user + sys); фоновая команда учитывает свой CPU сама, без двойного учёта CPU
дочерних процессов в планировщике. Веб-запросы не выполняют дополнительных SQL
для записи CPU: счётчики складываются в приватные минутные файлы
`storage/app/private/monitor-metrics`, с короткой неблокирующей блокировкой.
При занятом файле или ошибке записи измерение пропускается, а приложение продолжает
работать. Сырые запросы, токены, сообщения логов и пользовательские данные там
не сохраняются. Минутные снимки, файлы и состояние сводок очищаются через 7 дней
при работающем cron. На нескольких веб-серверах нужен общий приватный каталог
метрик и общий cache для блокировок; иначе статистика будет локальной.

Это **измеренный CPU PHP OSCalendar**, а не точный процент аккаунта Рег.ру:
MySQL, веб-сервер, другие сайты, внешние VM и запуск PHP до начала скрипта
не входят в счётчики. Недоступный `getrusage()` обозначается как отсутствие
измерений CPU. Load average относится к доступной системной среде (на хостинге
она может включать чужие процессы), а свободное место — к файловой системе,
не к квоте аккаунта. Пик памяти PHP не является общей RAM аккаунта.
Метрики предназначены для сравнения одинаковых периодов и стоимости запросов.
Описание системных счётчиков: [PHP getrusage](https://www.php.net/manual/en/function.getrusage.php).

В `/load` и в разделе нагрузки 12-часовой сводки HTTP 4xx разбиты по кодам
и фиксированным группам адресов: авторизация, аккаунт, выдача задач, результаты
парсинга, Telegram, календарь, подписки, неизвестные маршруты, статические файлы
и т. д. Например, можно отличить `404` на неизвестных адресах от `401` на входе
или `429` при выдаче задач. Полные URL, параметры, токены и ID в счётчики не
попадают. Запись использует те же минутные файлы, без дополнительных SQL на
HTTP-запросах. Старые файлы читаются как раньше; строка «Ответов 4xx с разбивкой:
X / Y» показывает, для какой части периода есть детализация. Данные до обновления
по кодам и адресам задним числом не восстанавливаются. В сообщении показываются
до восьми наиболее частых групп и кодов, остаток подсчитывается отдельно.

Рассылка хранит состояние отдельно для каждого администратора и временного слота.
При ошибке Telegram повторяется в течение двух часов после слота; подтверждённые
части длинной сводки повторно не отправляются. Потеря ответа после фактической
доставки всё ещё может привести к повтору. Старые пропущенные слоты пачкой
не рассылаются после длительного простоя.

**Ограничение контроля cron:** обычные парсеры только отправляют прежний heartbeat;
проверок сервера и watchdog в них нет. При выключенном cron бот по запросу
покажет устаревшую отметку, но не сможет самостоятельно запустить предупреждение
или сводку. Полное отключение хостинга также требует отдельного внешнего
наблюдателя. Для будущего наблюдателя подготовлен защищённый bearer-токеном
`GET /api/internal/monitor/health`: свежесть cron, задержки Telegram и количество
VM без heartbeat. Он ничего не запускает и не отправляет сообщения.

Установка: обновите бэкенд, выполните существующим PHP 8.4:

```bash
/opt/php/8.4/bin/php artisan migrate --force
/opt/php/8.4/bin/php artisan config:cache
/opt/php/8.4/bin/php artisan monitor:setup
```

Последняя команда обновляет меню существующего монитор-бота для работы через
тот же мост. Должны быть заполнены прежние `MONITOR_BOT_TOKEN`, `MONITOR_ADMIN_IDS`
и параметры моста. У PHP должны быть права записи в приватный каталог метрик.
Существующую ежеминутную запись `schedule:run` сохраните. Парсеры обновлять и
перезапускать для этого изменения не требуется. После одного-двух проходов cron
проверьте `/status`, `/load`, `/summary`; для сравнения двух 12-часовых окон
нужно накопить примерно сутки истории.

### Состояние, парсеры и ошибки

- `/status` / **Состояние**: ответ бэкенда и БД, число доступных VM, занятые слоты воркеров,
  готовая очередь, зависшие блокировки, сбои за 15 минут, последние успешные синхронизации
  и время последнего запуска проверки уведомлений (помогает проверить работу cron).
- `/parsers` / **Парсеры**: каждая VM, время последнего сигнала, занятые/доступные слоты,
  переданная версия. При отсутствии heartbeat более 5 минут VM считается не на связи;
  её старые показатели занятости не выдаются за актуальные.
- `/queue` / **Очередь**: задачи, срок выполнения которых наступил, с активным пользователем
  и подключением портала; будущие задачи не включаются. Зависшими считаются запуски
  `running` с истёкшим сроком блокировки.
- `/errors` / **Ошибки**: последние 8 неуспешных запусков, их ID, понятное название
  задачи, ID пользователя, причина и результат повторного выполнения. Время — по
  Красноярску. Успешный повтор проверяется по тому же `parser_task_id`, пользователю,
  источнику и типу задачи, причём повтор должен начаться после завершения сбоя.
  Успех другого рейса не считается восстановлением. Бот отдельно показывает
  выполняющийся повтор, истёкшую блокировку, следующий запуск/ожидание очереди,
  приостановку и новый сбой после успешного повтора. Для старых записей без задачи
  результат повторов обозначается как неизвестный. История включает восстановленные
  задачи и явно отделена от статистики последних 15 минут. Причина выбирается из
  фиксированных безопасных описаний; из метаданных допускается только известный
  тип исключения. Полный текст ошибки, URL и произвольный контекст логов в сообщение
  не копируются. Неизвестная причина так и обозначается. Повторные сбои — минимум
  3 неуспешных запуска одного типа для одного пользователя за 15 минут, не обязательно
  с одинаковым текстом ошибки. Данные повторов и метаданные загружаются пакетно,
  без отдельного запроса на каждый сбой; расписание и выполнение задач не меняются.

Уведомления: потеря/восстановление heartbeat VM, отсутствие всех VM, очередь старше
15 минут, истёкшие блокировки, повторные сбои и отсутствие успешного обновления расписания
у активного пользователя более 180 минут. Проверка — раз в минуту, поэтому есть задержка
до следующего запуска cron. Состояние уведомления хранится отдельно для каждого получателя
в БД: неизменившаяся проблема не повторяется; неотправленное сообщение повторяется при
следующей проверке. При восстановлении приходит отдельное сообщение. Возврат heartbeat
означает восстановление связи с supervisor, не доказательство исправности портала.

В `/status`, `/parsers`, `/queue` даты выводятся в UTC; `/errors`, `/load` и `/summary` используют Красноярск.
Занятость парсеров — **слоты воркеров, не CPU/RAM**. Доступность портала
напрямую не проверяется: видны результаты синхронизаций. Если упадёт сам хостинг,
бот тоже недоступен. При недоступности VDS-моста перестанут поступать команды, но исходящие
автоматические уведомления не зависят от моста. При недоступности БД проверки не работают;
команда состояния старается сообщить об ошибке БД, если обработка webhook ещё доступна.
Пустой `MONITOR_BOT_TOKEN` отключает автоматические уведомления.

## Frontend on the same domain

Build in `oscalendar-front` (Node.js 24+):

```bash
npm ci
VITE_API_URL=/api npm run build -- --base=/
```

Upload the contents of `dist/` into Laravel's `public/`: `public/index.html` and `public/assets/`.
Keep the existing `public/index.php`, `.htaccess`, and other backend files. Upload assets before
replacing `index.html`; keep previous hashed assets during the deployment for already-open tabs.
The generated frontend files are not committed to the backend repository.

The domain document root should point to Laravel's `public/`. Keep `index.php` first in the
index-file list. The web routes serve `public/index.html` for `/` and the known cabinet pages,
including direct visits/reloads; `/api/*` remains the backend. If the build is missing, these
pages return 503 rather than the Laravel welcome page. Unknown URLs and missing assets return 404.

After deploying updated backend routes, clear any previous route cache in the project directory.
For REG.RU with PHP 8.4:

```bash
/opt/php/8.4/bin/php artisan route:clear
```

Check `/`, `/login`, and a reload on `/airfase`. An unauthenticated request to `/api/account`
with `Accept: application/json` must still return 401, not the frontend HTML.

## AirFASE

### Upgrade from the former deviations module

Back up the database and deploy the backend and frontend together during a maintenance window (finish any running report import first). Migration `2026_09_17_140000_rename_deviations_to_airfase` renames the existing table to `airfase`, its indexes and MySQL foreign key, converts permission keys to `airfase.view/read/import` in every role and legacy user record, and renames the reader/importer role keys without changing their IDs or assignments. Default role labels become «Просмотр AirFASE» / «Импорт AirFASE»; custom labels are preserved. Rows, fingerprints and upload history are not rewritten. The old and new report-option caches are invalidated. Historical migrations deliberately retain their original names/schema; the new migration has a reverse `down()` for rollback together with the previous application release.

After uploading the new backend code, refresh Composer's optimized autoloader and clear cached configuration/routes before migrating:

```bash
composer install --no-dev --optimize-autoloader
/opt/php/8.4/bin/php artisan optimize:clear
/opt/php/8.4/bin/php artisan migrate --force
/opt/php/8.4/bin/php artisan config:cache
```

Then upload the matching frontend build before reopening access. The page and API now use `/airfase` and `/api/airfase`; `/account` returns `airfase_access` and the `airfase` navigation key. `/deviations` only redirects to `/airfase`; the old API is removed. Reload open browser tabs. Existing column preferences are read from the old browser key until the user next saves them under `oscalendar:airfase:columns:<user-id>`. No parser update is needed.

Shared database, independent of the portal parser. Deploy the backend before the frontend:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
```

PhpSpreadsheet requires PHP extensions including `gd`, `zip`, `mbstring`, `dom`, `xmlreader` and `xmlwriter`; Composer checks the complete requirements. Configure PHP `upload_max_filesize` to at least `10M`, `post_max_size` above `10M`, and the web server body limit accordingly.

Administrators have access automatically. Grant ordinary users the **Просмотр AirFASE** or **Импорт AirFASE** role through **Пользователи → Действия → Настройка пользователя**. These roles contain the following permissions (none are enabled for the basic user role):

- `airfase.view`: page/navigation.
- `airfase.read`: shared table, requires `airfase.view`.
- `airfase.import`: upload, requires `airfase.view` but not `airfase.read`.

Authenticated API:

- `POST /api/airfase/import`: multipart `file`, XLS/XLSX AirFASE report, up to 10 MiB. Returns `processed`, `inserted`, `duplicates`. Required headers are defined in `AirFase::COLUMNS`; event number/text/report count are inherited from group headings. Invalid rows reject the entire import. Formulas are not executed or accepted. The uploaded workbook is not archived: only normalized rows, original filename and uploader are stored.
- `GET /api/airfase`: Laravel pagination (`data`, `total`, `current_page`, `last_page`, `per_page`). `page` defaults to 1, `per_page` to 50 (maximum 500). `sort_by` defaults to `flight_date`, `sort_order` to `desc`. `group_by` orders groups on the server, then the selected sort orders rows inside each group. Groups may continue across pages.
- Filters: `date_from` / `date_to` in `YYYY-MM-DD`, plus `filters[field]` for any field in `AirFase::COLUMNS`. Text filters use literal substring matching, date and report count use equality; all conditions combine with AND. Sorting/grouping fields are allowlisted to the same columns.

Example: `/api/airfase?date_from=2025-12-01&date_to=2025-12-09&filters[event_number]=1004&group_by=aircraft_registration&sort_by=flight_date&sort_order=desc&per_page=100`.

Deduplication uses a unique SHA-256 key over the normalized event fields, excluding the report count, filename, uploader and import timestamps. Thus weekly/monthly overlap is skipped even if report totals differ. The first report count is retained as source metadata, not a live count of filtered results. The export has no unique occurrence ID: identical event rows are considered the same occurrence; rows with different actual values remain distinct. A malformed file does not modify existing records.

Run the API/import checks with `php artisan test --filter=AirFaseApiTest`. Optionally set `AIRFASE_SAMPLE` to a local AirFASE export to test importing it twice against an in-memory test database; personal exports are not committed.

## Roles and permissions

Users can hold several roles; access is the union of their role permissions. The `roles` table
stores a role name, description and permission keys, and `role_user` stores membership.
The permission catalog remains in `config/permissions.php`: only permissions implemented in code
can be selected. Individual `users.permissions` is retained for migration/rollback history and
is no longer an authorization source. Legacy `users.role` still distinguishes the original
local admin account from portal accounts for login/calendar setup; it no longer grants web admin access.

Initial roles: **Пользователь**, **Просмотр AirFASE**, **Импорт AirFASE**,
**Просмотр пользователей**, **Управление пользователями**, **Администратор**.
New accounts get the basic role, but permissions are inactive until approval (`status=active`).
The profile is always available to active users. Blocked, banned and pending users have no effective permissions.

Only holders of the protected **Администратор** role can create/edit roles or assign them.
`users.view` permits listing users; `users.manage` additionally permits ordinary user status changes,
not role assignment or modification of administrators. The administrator role cannot be edited/deleted,
the default user role cannot be deleted, and removing/blocking the last active admin is rejected.
Assigned custom roles cannot be deleted until their members are reassigned. The console command
`account:make-admin` continues to create/grant a system administrator for bootstrap or recovery.
Active users with `users.view` and `users.manage` (the “Управление пользователями” role)
receive new registration requests in their linked Telegram accounts and can approve them
using the inline button or open the list via `/pending` / “Заявки на доступ”. Permissions
are checked again on approval; revoked access invalidates old buttons. Already processed,
blocked or banned requests cannot be activated by these buttons. Managers cannot activate
administrator accounts. Existing Telegram admins also retain approval access.
Other bot admin commands (`/approve`, `/adduser`) still require `telegram_accounts.is_admin`;
assigning a web role does not set this flag. No frontend rebuild or migration is required.

The migration preserves existing users' exact permission sets, without automatically giving them
new rights. Nonstandard sets become shared **Перенесённые права #…** roles that administrators can
rename or replace later. Existing account IDs, portal credentials and Telegram links are untouched.

Admin API: `GET/POST /api/admin/roles`, `PATCH/DELETE /api/admin/roles/{id}`,
`GET /api/admin/permissions` (read-only catalog), and `PATCH /api/admin/users/{id}`
with optional `status` and `role_ids`. Old `permissions`/`role` payloads are rejected.
Role writes take `{name, description, permissions}`. Prerequisites `airfase.view` and
`users.view` are automatically included when dependent permissions are selected.

Deploy backend and frontend together: back up the database, enter Laravel maintenance mode,
upload the backend, run `php artisan migrate --force` and `php artisan optimize:clear`, upload
the new frontend build into `public`, then `php artisan up`. On REG.RU invoke artisan with
`/opt/php/8.4/bin/php`. No new Composer/NPM dependencies are required. The portal parser code is unchanged.
Reload existing browser tabs so their navigation and user-management forms use the new API.

Checks: `php artisan test --filter='RoleAccessTest|AccountApiTest|AirFaseApiTest'`;
frontend `tests/roles.browser.mjs` exercises the UI against mocked APIs in Vite preview.

## Internal API service token

Create a token for the parser VM:

```bash
php artisan internal-token:create parser-vm --ability=sync-result
```

The command prints the plain token once. Store it on the parser VM. The database stores only `token_hash` in `internal_api_tokens`.

For a second VM, run this **on the Laravel host, inside the oscalendar directory**:

```bash
php artisan internal-token:create parser-vm-2
```

Put the printed token in the second VM's parser `.env` as `INTERNAL_API_TOKEN`
and set `LOCKED_BY_PREFIX=parser-vm-2` (different from the first VM). Keep the
same backend URL and parser source. Restart the second VM's supervisor after
editing its environment. Creating a new token does not replace or revoke the
first token. Tokens and `.env` files must not be committed or posted in logs.
The optional `--ability` values are currently metadata, not enforced access scopes.

Heartbeat renewal returns HTTP 409 without modifying the run or task when the
run is closed, either lease has expired, or task status/attempt/owner no longer
matches the run. The first heartbeat may transfer a supervisor claim to its
worker; later heartbeats cannot change that worker's identity. Expiry is checked
after locking the run and task in a transaction. An expired lease cannot be
revived even before another VM claims the task. This guards lease renewal, not
remote cancellation of portal requests already executing on the old VM.

Every internal request must include:

```http
Authorization: Bearer <plain-token>
Content-Type: application/json
Accept: application/json
```

## Parser endpoints

All parser endpoints require the internal Bearer token.

Recommended parser VM flow:

1. Supervisor calls `POST /api/internal/parser-jobs/claim`.
2. If `job` is not `null`, supervisor starts one isolated worker process for that job.
3. Worker dispatches `roster_refresh`, `flight_details`, or `acknowledge_roster_changes` from `job.task_type`.
4. Worker may call heartbeat while parsing.
5. Worker sends incremental data to `POST /api/internal/sync-runs/{id}/partial-result`.
6. Worker closes the execution through `POST /api/internal/sync-runs/{id}/finish`.

`parser_tasks` stores recurring schedules and leases. `sync_runs.worker_id` stores the worker that executed each attempt together with timing, duration, status, error, and counters. A task returns to `scheduled` after a run; it is not duplicated for every interval.

Claim one user job:

```http
POST /api/internal/parser-jobs/claim
```

Request:

```json
{
  "source": "rossiya_edu",
  "portal": "rossiya_edu",
  "locked_by": "parser-vm-1:supervisor",
  "lock_seconds": 900,
  "user_id": null,
  "capabilities": ["typed_tasks_v1"]
}
```

The capability is required so an old monolithic worker cannot claim a typed task during a mixed-version deployment.

Response when a job exists:

```json
{
  "ok": true,
  "job": {
    "sync_run_id": 123,
    "task_id": 45,
    "task_type": "flight_details",
    "task_payload": {
      "roster_item_id": 78,
      "source_external_id": "1631777",
      "source_request_raw": "1631777,2026-08-08 10:00:00.000,1",
      "boards_raw": "RA-89123",
      "starts_at": "2026-08-08T10:00:00+00:00",
      "ends_at": "2026-08-08T12:00:00+00:00",
      "roster_updated_at": "2026-08-07T12:00:00+00:00"
    },
    "user_id": 1,
    "source": "rossiya_edu",
    "portal": "rossiya_edu",
    "login": "portal-login",
    "password": "decrypted-password",
    "attempt": 1,
    "locked_by": "parser-vm-1:supervisor",
    "lock_expires_at": "2026-07-10T12:15:00+00:00"
  }
}
```

`roster_refresh` payload contains the current and next month as `months`. Its roster chunks create or refresh one `flight_details` task per eligible roster item.

Long trips use the roster's actual arrival timestamp for scheduling detail refreshes. Corrected trips from the last two months with no saved segments can receive a recovery task even after their normal refresh window ends. A segment marked `source_payload.ops_enriched=false` updates its schedule but preserves any previously stored board, stands, crew, defects and OPS details. Deploy this backend support before the corresponding parser update on every VM; no migration is required. The calendar emits one event per saved segment and omits the parent trip once its segments are available.

For non-flight events, the parser supplies `ends_at` from the route's `[до …]` marker. Date-only periods such as leave use `source_payload.all_day=true` and an exclusive `ends_at` at midnight after the last included day. The calendar emits `DTSTART;VALUE=DATE` and `DTEND;VALUE=DATE` for these periods, while timed events retain UTC timestamps. Existing roster IDs/calendar UIDs are preserved when end dates are populated. Deploy the backend before the parser and let roster/calendar feeds refresh; no migration is required.

When a roster page contains the acknowledgement button or `warning`/`plan_new` markup, Laravel stores a versioned `roster_change_event`. A new change hash always produces a new Telegram message. The message shows the complete previous task and a `Было`/`Стало` list only for fields whose values changed. The inline acknowledgement button schedules a high-priority `acknowledge_roster_changes` task; it never calls the portal from the webhook request.

The acknowledgement task is serialized only against `roster_refresh` for the same user. Flight-detail tasks remain concurrent. After the VM posts `accept=1`, it reloads the month and Laravel sends the confirmation with the current task only after the portal reports a confirmed form and removes all `warning`/`plan_new` markup.

The VM advertises `roster_acknowledgement_v1` while claiming jobs. Laravel does not give acknowledgement tasks to an older parser that only supports the original typed-task contract.

Flight detail cadence is based on the current distance to the flight:

- within 24 hours or currently in progress: 15 minutes;
- 1-3 days: 1 hour;
- 3-4 days: 3 hours;
- 4-7 days: 6 hours;
- 7+ days: 12 hours;
- during the first 24 hours after completion: 1 hour;
- later than 24 hours after completion: task becomes `completed`.

Configure scheduling and per-user parallelism:

```env
PARSER_ROSTER_INTERVAL_MINUTES=30
PARSER_RETRY_INTERVAL_MINUTES=10
PARSER_MAX_CONCURRENT_PER_USER=3
```

The working plan (`roster_refresh`) repeats every 30 minutes by default, measured
from the start of the preceding run. Flight details retain the cadence above;
pilot checks retain their 24-hour cadence. Existing deployments must set
`PARSER_ROSTER_INTERVAL_MINUTES=30` in the backend `.env` and rebuild cached
configuration with `php artisan config:cache` if configuration is cached.
Already scheduled tasks keep their next run time; the new interval applies
when they next finish successfully. No bulk rescheduling is required.

Parser VM polling is independent of this interval: `SUPERVISOR_SLEEP_SECONDS=30`
in each VM's environment sets the pause between supervisor cycles. Restart the
supervisor after changing it. Reducing 60 to 30 seconds approximately doubles
empty polling requests (up to 2,880 per day per idle supervisor), while changing
the working-plan interval from 60 to 30 minutes can double successful plan syncs.

Check-task discovery batches existing task states before loading users, roles,
and subscription payments. Already scheduled/running tasks need no per-user
discovery queries; missing, paused, or completed tasks still undergo the same
access checks before creation/reactivation. Job execution also retains its access
check. This optimization needs only a backend code update, with no migration or
parser restart, and does not change any parsing intervals.

Run `php artisan migrate --force` after deployment to create the task, execution, and roster-change event tables.

Response when no users are ready:

```json
{
  "ok": true,
  "job": null
}
```

Extend a running job lock:

```http
POST /api/internal/parser-jobs/{sync_run_id}/heartbeat
```

Request:

```json
{
  "locked_by": "parser-vm-1:worker-42",
  "lock_seconds": 900
}
```

Main result endpoint:

```http
POST /api/internal/sync-result
```

Minimal payload shape:

```json
{
  "user_id": 1,
  "source": "rossiya_edu",
  "trigger": "scheduler",
  "parsed_at": "2026-07-10T00:00:00Z",
  "roster_items": [],
  "flight_segments": []
}
```

Optional explicit sync run lifecycle:

```http
POST /api/internal/sync-runs/start
POST /api/internal/sync-runs/{id}/log
POST /api/internal/sync-runs/{id}/finish
```

If the parser starts a run explicitly, pass the returned `sync_run_id` into `/api/internal/sync-result`.

For the job API, `sync_run_id` comes from `/parser-jobs/claim`; pass it into `/sync-result`.

Finish a failed job without parsed data:

```http
POST /api/internal/sync-runs/{sync_run_id}/finish
```

```json
{
  "status": "failed",
  "error_text": "Portal login failed",
  "stats": {
    "items_found": 0,
    "segments_found": 0
  }
}
```

For `flight_details` only, a worker may finish with `{"status":"skipped","stats":{"skip_reason":"roster_item_removed"}}` after fetching and validating a fresh monthly workplan that confirms the assignment is absent or marked removed. Empty details alone are not proof of removal. This closes the run without a failure, without recording a successful detail refresh, and without replacing stored flight segments. The recurring task completes unless a concurrent roster update requested a refresh of a restored assignment. Deploy the backend support before updating/restarting parser supervisors; no database migration is needed. Existing historical failures are unchanged.

Append parser log entry:

```http
POST /api/internal/sync-runs/{sync_run_id}/log
```

```json
{
  "level": "error",
  "message": "Portal login failed",
  "context": {
    "step": "login"
  }
}
```

Sensitive context keys such as `password`, `token`, `authorization`, and `phones` are redacted before storage.

Parser API diagnostics are written to the default Laravel log:

```text
storage/logs/laravel.log
```

Useful log messages:

```text
Internal API authenticated
Parser job claim requested
Parser job claimed
Parser job claim returned no job
Parser job heartbeat requested
Sync result received
Sync result stored
Sync run finish requested
Sync run log requested
```

The logs include ids, statuses, counts, lock owner, and context keys. They do not include decrypted portal passwords or full parser payloads.

If a worker lease expires, Laravel closes its execution as failed and makes the same recurring task immediately claimable again.

## Idempotency

`roster_items` are matched by `user_id + source + source_external_id` when `source_external_id` exists. Otherwise the backend computes and uses `source_hash`.

`flight_segments` are matched by `user_id + source + source_para_id + flight_number + starts_at` when those fields exist. Otherwise the backend computes and uses `source_hash`.

Crew and deferred/MEL rows are recreated for the matched segment inside the same DB transaction.

## Calendar and Telegram foundation

Calendar feed URL:

```http
GET /api/calendar/{long-random-token}.ics
```

Telegram bridge target:

```http
POST /api/telegram/webhook
```

## Telegram bot

Incoming updates and all outgoing Bot API requests use **bot-hub at
`https://tg.volodimir-k.su:9443`**. Existing menus, registration, portal password changes,
calendar links and notification queues are retained. No direct Telegram fallback is used.
The PHP example bot is not installed over the Laravel business logic.

Configure the hosting environment (keep existing tokens):

```dotenv
APP_URL=https://oscalendar.ru
TELEGRAM_BOT_TOKEN=your_existing_bot_token
TELEGRAM_API_BASE_URL=https://tg.volodimir-k.su:9443
# Optional separate technical bot:
MONITOR_BOT_TOKEN=your_monitor_bot_token
MONITOR_ADMIN_IDS=your_numeric_telegram_id
```

`TELEGRAM_BRIDGE_NAME`, `TELEGRAM_BRIDGE_SECRET` and `MONITOR_BRIDGE_NAME` are obsolete.
Old `X-TG-*` headers cannot authorize a callback. Each bot requires:

```php
hash_hmac('sha256', 'bot-hub-forward-v1', $botToken)
```

as the `X-Bot-Hub-Secret` header. The two callbacks share the same authentication and
receipt middleware, using their own tokens. Both support POST updates and a protected
`GET ?hub_check=1`. The health check calls only `getMe` through bot-hub and returns
`bot_hub: ready`, the numeric bot ID and `api_base`; it sends no chat messages.

Deploy the backend and run on the **hosting server**:

```bash
/opt/php/8.4/bin/php artisan migrate --force
/opt/php/8.4/bin/php artisan route:clear
/opt/php/8.4/bin/php artisan config:cache
```

On the **bot-hub VPS**, with bot-hubctl 2026.11.10.3 installed, remove only these bots
from the old poller's list before registering them (leave other bots/services running):

```bash
bot-hubctl add oscalendar --callback https://oscalendar.ru/api/telegram/webhook
# If MONITOR_BOT_TOKEN is configured, register this second token separately:
bot-hubctl add oscalendar-monitor --callback https://oscalendar.ru/api/telegram/monitor/webhook
```

Enter the corresponding token at each hidden prompt. bot-hubctl verifies the callback
and registers the Telegram webhook; do not call `setWebhook` manually. Then send `/start`
to the ordinary bot and, if configured, run `monitor:setup` on the hosting server and send
`/start` to the technical bot. Registration/verification itself sends no chat messages.

Diagnostics on the VPS:

```bash
bot-hubctl verify oscalendar
bot-hubctl verify oscalendar-monitor
```

No frontend or parser deployment is required for this transport change.

Processed update IDs are stored in `telegram_webhook_updates`, separately for each bot,
without message bodies, passwords or tokens. The bot identity is derived from the token's
numeric prefix, so rotating a token for the same bot retains deduplication. A unique key
and row lock serialize concurrent duplicate deliveries. Handler database changes and the
processed receipt commit in one transaction; processing or outgoing API failure rolls
them back and returns a safe HTTP 503, allowing bot-hub to retry. Successful duplicates
return HTTP 200 without applying the action again. Do not delete these receipts during a
routine cleanup: queued duplicates must remain recognizable. No automatic database
transaction retries or immediate outgoing HTTP retries are performed.

Outgoing sends are synchronous and cannot be rolled back with the database. If a reply
was already sent before a later operation failed, or a network interruption hides the send
result, a reply can appear twice on retry. This is not a guarantee of exactly-once chat
delivery. Background notification queues retain their own retry policies and persist
successful recipients before attempting later ones; a failed Telegram authentication notice
still allows its existing push fallback. bot-hubctl owns `setWebhook`, `deleteWebhook`,
`getUpdates`, `logOut` and `close`; application clients reject these management methods.

Bot diagnostics use the default Laravel log, `storage/logs/laravel.log`. Logs include update
IDs, chat/user IDs, safe method/status and exception class metadata. API URLs containing
tokens, raw API response bodies, incoming message text and HMAC values are not logged.

Create the first Telegram bot admin from console:

```bash
php artisan telegram:make-admin 123456789 --name="Admin"
```

The web cabinet administrator is a separate local account and does not use anyone's portal credentials:

```bash
php artisan account:make-admin oscalendar-admin --name="Administrator"
```

The command asks for the password without displaying or storing it in shell history.

An existing test user can have a separate local web login while keeping another user's portal credentials for parsing:

```bash
php artisan account:set-local-login @Infernal1248 oscalendar-vladimir
```

Run this on the Laravel server. The first argument may instead be the exact `users.id`. The command requires an unambiguous existing user, displays their ID/name for confirmation, and asks for a password of at least 12 characters twice. It does not create a user, grant admin rights, unblock the user, or change portal credentials, Telegram links, permissions, calendar links or schedule data. Existing web tokens for that user are revoked. Running it again also changes the local password.

Users with a local login authenticate only with that login, not with portal credentials. Other users retain portal login. Thus after assigning a local login to the test user, their shared portal login resolves to the remaining ordinary user. If more than one eligible user still shares a portal login, web login is rejected instead of choosing the first record. Assign the local login immediately after deploying this change to restore the shared portal user's login. No migration or parser/frontend update is needed.

User flow:

1. User sends `/start`.
2. Bot asks display name.
3. Bot asks portal login.
4. Bot asks portal password and stores it encrypted in `portal_credentials.password_encrypted`.
5. If the user was not pre-approved by admin, `users.status` remains `pending`.
6. An approver confirms the request in Telegram or the cabinet without assigning a position. Positions and flight units are assigned separately in the cabinet. Legacy administrator commands `/approve TELEGRAM_ID` and `/adduser TELEGRAM_ID` also approve without classification.

Admin commands:

```text
/pending
/approve TELEGRAM_ID
/adduser TELEGRAM_ID
```

Regular menu:

```text
Список рейсов
Ближайшее кольцо
Ближайший рейс
Мой календарь
Сменить пароль
```

## September 2026: reports, acknowledgement and pilot positions

Deploy **backend → migrations → frontend**. Back up the database first. The existing parser supports acknowledgement tasks from both Telegram and the personal account; no parser update is required.

On REG.RU, from the Laravel project directory:

```bash
/opt/php/8.4/bin/php artisan migrate --force
/opt/php/8.4/bin/php artisan optimize:clear
```

Upload the new frontend `dist` contents to `public`, preserving `index.php` and `.htaccess`. No new Composer or Python dependencies are required. Reload existing browser tabs after deployment.

- `/green-zone` and `/rrj-express` have separate tables and opt-in reader/importer roles. Existing ordinary users are not granted these roles by the migration. Admin assigns them in user settings. XLS/XLSX imports use the common reader, validate all rows before writing and skip duplicate fingerprints, excluding export-period event totals. Files must have the matching report's headers; `.xlsx.xls` is detected by content. Without an occurrence ID, identical event rows cannot be distinguished; corrected rows are new records, not edits to previous imports.
- `GET /api/{airfase|green-zone|rrj-express}/metadata` supplies column definitions, numeric fields and distinct dropdown options shared by all readers of that report. Reading metadata requires the report's view+read permissions. Each table has its own permanent Laravel cache, invalidated after an import adds records to that table and rebuilt on the next request. Duplicate-only or rejected imports leave it unchanged. AirFase: event text, level, aircraft type, parameter, pilot position, flight unit. Green zone: aircraft type, pilot position, flight unit. RRJ-Express: event text, pilot position, flight unit. The existing frontend renders these options as searchable dropdowns and refreshes metadata after importing; no frontend rebuild or database migration is needed for this cache change. All filtering, ordering, grouping and pagination (maximum 500) run on the server.
- `POST /api/change-history/{id}/acknowledge` requires `history.view`, checks ownership/current status and queues the same operation as Telegram. `GET /api/change-history/pending-count` counts only pending current-period/future changes. Past UTC months and snapshots where the portal no longer requires acknowledgement become superseded. Web status refreshes every 15 seconds; sidebar count every 60 seconds and on tab focus.
- The roster identity migration allows A → B → A to create a new event without re-enabling old buttons. Hashes now include addition/deletion type; existing pending snapshots may be superseded once at the first refresh after upgrade. Downgrading the identity migration is refused if repeated historical versions exist, rather than deleting history.
- `pilot`, `unit-head`, `senior-leader` are protected positions with no additional functional permissions; they now determine report row scope (see below). Telegram only approves registrations; no position is assigned automatically. Managers can approve and separately set positions in the cabinet, but cannot assign access roles. Old Telegram classification buttons no longer modify users. Position and unit are not returned in the user's own `/account` response.
- `GET /api/admin/flight-units` requires `users.view` + `users.manage` and merges the three cached `flight_unit` lists, removing blanks and duplicates and sorting the result. It has no additional combined cache and does not query report tables when their caches are warm. Direct database changes require invalidating the affected report cache; per-table cache locks coordinate rebuilding and invalidation. No periodic job or extra dependency is needed. Assigning a unit head requires a value from this list, checked on the backend too. The existing `users.unit_number` API/storage name is retained for compatibility, but migration `2026_09_14_000004_expand_user_flight_unit` expands it to a nullable 255-character flight unit name. Existing values are preserved; no automatic position changes occur. Deploy backend/migrations before the new frontend; this feature does not change the parser.

Checks: `php artisan test --filter='AirfaseReportsTest|PilotRolesTest|RosterAcknowledgementTest|TelegramApprovalTest|ParserTaskFlowTest'`.
To include private local sample files, set `RRJ_SAMPLE` and `GREEN_SAMPLE` to their paths. Tests use a temporary SQLite database and mock Telegram; samples are not committed or imported into the live database.

## Portal profile and report row scope

Deploy backend first and run `/opt/php/8.4/bin/php artisan migrate --force`, then update/restart the parser supervisors and deploy the rebuilt frontend. No new dependencies, environment variables or jobs are required. Back up the database before migration. The next normal roster refresh populates each account's profile; existing schedules, logins, Telegram links and display names are not changed.

`portal_profiles` stores a separate profile per **OSCalendar user ID**: portal source, full name, personnel number (a string preserving leading zeroes), sync timestamp and a private small avatar. The parser downloads the avatar through its existing authenticated portal session; JPEG/PNG/WebP up to 512 KiB are stored as base64 in the profile table, not exposed as public files. `/api/account` supplies identity and photo availability, while authenticated `/api/account/photo` supplies only the caller's photo. Failed profile downloads preserve previous data; failed photo downloads preserve identity and the previous photo. A changed identity clears the old photo. Older sync snapshots cannot overwrite newer profiles. Accounts sharing portal credentials will receive the same portal identity, while keeping separate account records.

All three report APIs scope rows on the backend, before user filters, grouping, pagination and counts. Metadata dropdowns are shared across the entire report table; selecting a value with no accessible rows returns an empty result, never another user's records:

- `pilot`: either `pilot_personnel_number` + full `pilot_name`, or `captain_code` + full `captain_name` must match the profile. `captain_code` is the captain's personnel number. Both identifiers must belong to the same person slot; matching both slots does not duplicate the row. Name matching normalizes whitespace, case and ё/е, but does not guess initials or match on name/number alone.
- `unit-head`: exact assigned `users.unit_number` / report `flight_unit`, selected through the existing directory.
- `senior-leader` and administrator: all rows, still subject to existing report permissions.
- Unassigned position, missing pilot profile or missing unit: no rows, with an explanatory metadata `access_notice`. Positions are not automatically assigned by this migration.

Import permissions remain independent: importing writes to the shared report tables and does not grant visibility to all imported rows. The flight-unit directory for authorized user managers remains global so they can assign units. Indexes on personnel number, captain code and flight unit avoid scanning all report rows for common access checks.

Checks: `php vendor/bin/phpunit --filter='PortalProfileTest|ReportVisibilityTest|AirFaseApiTest|AirfaseReportsTest'`.

### Cached flight documents

Flight detail sync downloads EPZ (the print/download URL, falling back to its view URL) and OFP PDFs through the parser's authenticated portal session. Files are uploaded individually as multipart requests to `POST /api/internal/sync-runs/{syncRun}/documents`. The backend binds each upload to the active flight-details run, its owner, ring, segment identity and current source URL. Non-PDF/truncated responses and files larger than 20 MiB are rejected. A failed refresh preserves the last successful copy. Identical bytes update the successful-check time without changing the content-update time.

`flight_documents` holds source URL, owner, segment, type, private path, hash, size, successful-check/content-change/attempt/error timestamps and expiry. PDFs reside on the private `flight_documents` disk (`storage/app/private/flight-documents`); do **not** expose this directory through the web server. Authenticated `GET /api/workplan/flights/{id}/documents/{epz|ofp}?download=0|1` requires the same workplan permission as flight details and checks ownership, active assignment and expiry. Responses are private/no-store. The UI fetches with its bearer token and previews the returned PDF locally, without tokens in URLs.

Retention is sixty days after the later of the roster assignment's end and the last known segment's end. Expiry is recalculated from current dates when serving/pruning, so a rescheduled ring is respected. Unknown end dates prevent caching until an end becomes available. Expired copies cannot be served or uploaded again; metadata and portal URLs remain. `php artisan flight-documents:prune` runs hourly through Laravel's scheduler and removes expired copies and orphaned files older than a day.

Deployment: deploy the backend and run `php artisan migrate --force` before deploying the updated parser/frontend. Keep the standard once-per-minute `php artisan schedule:run` cron active. Allow multipart bodies above 20 MiB in the web server and PHP (`upload_max_filesize=20M`, `post_max_size=24M`, nginx `client_max_body_size 24m` or equivalent). Ensure the PHP process can write the private directory. Existing documents populate on the next scheduled flight-detail sync; no bulk backfill is performed. OpenSky buttons retain the portal's own viewing/download behavior (in particular its Content-Disposition response).

### Telegram roster delivery (October 2026)

Partial parser results no longer perform Telegram HTTP calls. Committed `roster_change_events` act as the durable delivery backlog. After deploying the backend, run `php artisan migrate --force` and keep the once-per-minute Laravel `schedule:run` cron enabled. The scheduler starts `telegram:notify-roster` in the background; no queue daemon is required. For a manual delivery pass use `php artisan telegram:notify-roster` (this sends real notifications). A shared cache lock prevents parallel delivery commands; production must use a shared cache if multiple application servers run the scheduler.

Before spawning `telegram:notify-roster`, the scheduler checks for due work using
the same query as the delivery command: pending notifications, acknowledgement
notifications, or unremoved buttons, respecting `telegram_retry_at`. Empty queues
skip both the PHP worker startup and its subsequent `schedule:finish`. Expiration
of past periods still runs in the scheduler, including when all notifications have
already been delivered, so old buttons remain eligible for cleanup. The worker
keeps its existing locks, recipient deduplication, batch size and retry policy.
A preflight error logs only the exception class and falls back to launching the
worker, rather than suppressing delivery or aborting the remaining scheduler tasks.
New work arriving after the check waits for the next minute, as with the existing
minute schedule. This optimization requires only the backend code update; no new
migration, cron entry, environment setting or parser restart is needed. Compare
the Telegram delivery and background-completion CPU groups in `/load` after a
full hour.

`checks:notify` also uses a preflight on its existing five-minute schedule.
`PilotCheckReminderQueue` shares the actual sender's eligibility rules: visible
current checks, extended/admin access, notification preferences, the user's local
calendar date, 14/10/7/3-day intervals, configured Telegram/push recipients, and
each recipient's delivery identity. Already sent recipients and retries whose
15-minute delay has not elapsed do not trigger a worker. Preflight never sends
notifications or creates delivery rows; the background worker still takes its
original lock, rechecks date edits/removal, and persists attempts before sending.
The preflight scan checks a one-second budget between records and falls back to
the old background launch on a timeout or query error. The worker retains its
45-second sending/scanning budget. If work arrives after the preflight, it is
checked on the next five-minute tick. No migration, environment change, parser
update, or extra cron entry is required; update the backend code and compare
the reminder and background-completion CPU groups in `/load` after a full hour.

The worker sends pending/current roster notifications, acknowledged confirmations and removes obsolete buttons. Failed attempts are retried after 2, 4, 8, 16 and then 30 minutes. Successful recipients and individual keyboard removals are persisted, so other failed recipients do not cause them to be repeated. Telegram's `400 message is not modified` is an already-applied edit, not an error. Historical messages get one cleanup pass before that state is recorded. Disconnected Telegram no longer turns a successful parser save into HTTP 500 or holds its response open. A timeout after Telegram accepted a send still has an ambiguous outcome; this mechanism does not guarantee exactly-once delivery.

Connection-failure logs include elapsed milliseconds and cURL errno when available, without exception URLs containing the bot token. These metrics help distinguish connectivity problems from normal no-op edits; network failures still require checking the backend server's path to Telegram.

### Проверки и допуски (расширенная подписка)

Страница `/pilot-checks` показывает только квалификационные проверки, подтверждения полномочий ПИ и пилота-экзаменатора из категории «Летные проверки» основной таблицы OpenSky (отдельно по типам ВС) и отдельные пользовательские проверки (название и дата). Портальные даты доступны только для чтения. Должность сохраняется вместе с профилем; первый год, инструкторство и деление периодов не рассчитываются.

Сначала обновить бэкенд и выполнить `php artisan migrate --force`, затем обновить фронтенд и все парсеры. Парсеры объявляют capability `checks_v1`: старые машины не получают новый тип задач. `checks_refresh` создаётся для активной расширенной подписки (и администратора с активными учётными данными портала); после успеха повторяется через 24 часа. Сбой использует обычный интервал повторов парсера, не затирая предыдущий снимок. Исчезнувшие/заменённые строки сохраняются как неактуальные; повторная отправка одного снимка идемпотентна.

Кнопка «Обновить» вызывает `POST /api/pilot-checks/refresh` и ставит существующую задачу в очередь немедленно; повторные клики не создают дубликатов. Интерфейс различает ожидание, выполнение и завершение синхронизации. В ответе списка есть `refresh_state`, `confirmation_state`, `next_sync_at` и отдельный снимок `certificates` с главной страницы портала.

Подтверждение сертификата требует миграции `2026_10_27_000001_add_pilot_check_certificates` и парсеров с capability `check_certificates_v1`. `POST /api/pilot-checks/confirm-certificate` принимает `acknowledged: true` и версию показанного снимка. Создаётся отдельная задача `checks_confirm_certificate`, которая проверяет неизменность сертификатов и выполняет только известное действие `/index/confirm_cr_educ-3` один раз для обеих строк. Ошибка или истечение блокировки не запускает действие повторно автоматически. Ежедневная синхронизация только читает кнопку; даты основной таблицы допусков и сведения о сертификатах хранятся раздельно. Старые парсеры не получают задачи подтверждения и не стирают снимок сертификатов при обычном обновлении.

Существующий cron `schedule:run` запускает `checks:notify` каждые пять минут. Напоминания о сроках OpenSky и пользовательских датах отправляются за 14/10/7/3 календарных дня по часовому поясу пользователя. Используются существующие Telegram-привязки/настройка Telegram и зарегистрированные push-устройства; общий переключатель на странице отключает оба канала для проверок. Успех записывается отдельно для каждого получателя, даты и интервала; ошибки повторяются через 15 минут в пределах дня напоминания. Пропущенные дни задним числом не рассылаются. При потере ответа провайдера после фактической доставки возможен повтор (гарантии exactly-once нет). По истечении подписки парсинг и напоминания прекращаются, данные сохраняются.

Парсер таблицы проверен на HTML-примерах по заголовкам со скриншотов, включая rowspan. Для проверки совместимости с текущей разметкой закрытого OpenSky нужен авторизованный запуск на рабочей машине или обезличенный HTML таблицы/блока профиля. Неопознанная таблица или некорректная дата считаются ошибкой, а не пустым набором допусков.

### Бот НПД: платежи и чеки

После миграции задайте в серверном `.env` отдельный `NPD_API_SECRET` (например, результат `openssl rand -hex 32`) и выполните `php artisan config:clear` и `php artisan route:clear`. Тот же секрет укажите у бота. Пустой секрет закрывает API. Не используйте ключ ЮKassa или ключ парсера.

- `payments_url`: `https://oscalendar.ru/api/npd/payments`
- `receipt_url`: `https://oscalendar.ru/api/npd/receipts`
- Заголовки: `Authorization: Bearer <NPD_API_SECRET>`, `Accept: application/json`; POST также `Content-Type: application/json`.

Начало выдачи зафиксировано в `config/npd.php`: **2026-10-13 17:32:56 +07:00** (10:32:56 UTC). Граница применяется к фактическому `paid_at`, подтверждённому серверным запросом ЮKassa, а не к созданию заказа или времени установки обновления. Старые оплаты исключены. После этой границы не оформляйте чеки параллельно вручную и ботом без сверки.

GET без параметров возвращает `{"payments":[...]}`: до 100 старейших успешных live-оплат текущего магазина с завершённой серверной обработкой. Поля: строковые `shop_id`, `payment_id`, `status: succeeded`, `test: false`, целые `amount_kopecks` без вычета комиссии, `currency: RUB`, `paid_at` ISO8601 с часовым поясом, сохранённое описание оплаченного заказа, `buyer: {"type":"PERSON"}`. Снимок фиксируется при первой выдаче; GET не помечает оплату обработанной. Текущий checkout предназначен для физлиц.

POST принимает `shop_id`, `payment_id`, `amount_kopecks`, `currency`, `receipt_id`, `receipt_url`. Принимаются ссылки вида `https://lknpd.nalog.ru/api/v1/receipt/<12 цифр ИНН>/<receipt_id>/print`. Callback допускается только для ранее выданной оплаты, сверяется с сохранённым снимком. Ответ 204 возвращается после фиксации чека в транзакции. Повтор идентичного результата также 204; несовпадение суммы/валюты или другой чек — 409; неизвестная оплата — 404; неверные поля — 422; неверный ключ — 401. Отправки писем/сообщений при callback нет. Ссылка появляется в истории платежей владельца в профиле после обновления страницы (нужен новый фронтенд).

Временно исключить платёж, требующий ручного разбора (ID платежа ЮKassa):
```bash
php artisan npd:defer PAYMENT_ID --hours=24
php artisan npd:defer PAYMENT_ID --hours=0
```
Вторая команда снимает исключение. Это не отменяет уже полученное задание в SQLite бота и не запрещает callback. Не очищайте снимок или сохранённый чек для повторного оформления. Возвраты и аннулирование чеков этим API не выполняются.


### Передача PDF при блокировке multipart на хостинге
Парсер передаёт PDF как JSON-поле `content_base64`; Laravel строго декодирует его, проверяет лимит 20 MiB, PDF и принадлежность активному запуску. Старый multipart остаётся совместимым на бэкенде. Сначала обновить бэкенд, затем все парсеры и перезапустить их supervisor. Миграция для изменения формата не нужна. Для максимального PDF 20 MiB JSON занимает около 27 MiB: лимит тела запроса сервера/PHP должен быть не менее 28 MiB (например, 32M), запас PHP memory_limit — 256M. Для небольших документов прежних лимитов может быть достаточно.

## Final flight reports and statistics

`/statistics` shows flight totals for the selected month, PF takeoffs/landings, aircraft,
registration, airport and route breakdowns. Data is separate from roster/OPS;
report ingestion never updates existing flight details. All populated workbook
cells, their formats/types and merged ranges are retained in `flight_reports.data`;
compact extracted fields are also retained in `summary` for statistics queries.
Flight durations count for every matching PIC/CO crew member. PF is matched only by
portal personnel number. Reports without a matching flight crew identity remain
visible but do not invent personal flight time. Duty/rest data is stored, not shown.

Deployment order:
1. Deploy backend and run `php artisan migrate --force` and `php artisan optimize:clear`.
2. Update parser dependencies and restart every supervisor. Workers advertise
   `flight_reports_v1`; older workers cannot claim these jobs.
3. Deploy the front-end build.
4. Run `php artisan flight-reports:schedule` to queue historical completed roster
   items with a portal detail request, including those without stored flight segments.
   This also runs hourly via `schedule:run`.
   Use `php artisan flight-reports:schedule --retry` to requeue existing non-running
   tasks for all active accounts and reopen their seven-day retry window. Running
   tasks are left alone. Neither command has a historical date cutoff. Reports
   without a stored segment are saved independently; roster data is not modified.
   Historical items with a missing end date are also queued once their start is past.
   The parser checks the actual portal flight row has ended and is fully filled in
   before importing its report; no end date is invented in the roster.

Jobs use the authenticated portal report button, require the row to say
«Заполнено полностью», and retry/check corrections daily for seven days after task
creation. They have lower priority than roster/details jobs. Historical reports
are attempted without an age cutoff; unavailable portal archives cannot be
reconstructed from planned data. `reports_found` is recorded in sync-run stats.

PDF retention is 60 days after the ring ends. XLSX files are kept on the private
`flight_reports` disk for 60 days after initial import or changed content, including
backfill. Unchanged retries do not renew retention. The daily
`flight-reports:prune` command deletes expired files, retaining parsed data and
statistics. Downloads are authenticated and scoped to the owning user.

### Refresh historical roster months

Run `php artisan roster:refresh-history --from=2026-08 --to=2026-10` to re-fetch
an inclusive month range for all active users with active Rossiya portal credentials.
Each account/month has one reusable, one-off `roster_refresh` task. Running history
tasks are left untouched; successful tasks complete instead of recurring. Normal
current/next-month polling remains separate. Existing parsers already support the
month payload. No records are deleted by the command; normal roster reconciliation
applies when the portal response arrives. After completion run
`php artisan flight-reports:schedule` to queue reports for newly discovered flights.

### Unified flight file storage

PDF and XLSX files now share the `flight_files` disk rooted at `storage/app/private`:
`{user_id}/{flight_segment_id}/ofp.pdf`, `epz.pdf`, and `report.xlsx`.
Historical reports without a segment use `{user_id}/0/{report_id}/report.xlsx`;
no synthetic flight is created. If a subsequent import resolves the segment, the
report moves to its flight folder. The original disks remain available for records
not yet migrated, selected by each record's `storage_disk` column.

Deploy backend, then run:

```bash
/opt/php/8.4/bin/php artisan migrate --force
/opt/php/8.4/bin/php artisan optimize:clear
/opt/php/8.4/bin/php artisan flight-files:organize
```

The organizer locks each record, checks source and destination contents, writes
and verifies a temporary copy, updates the database, and deletes the old copy only
after commit. It can be rerun safely; missing source files retain their references
and are reported. Conflicting destinations stop migration without overwriting.
Expiry and parsed statistics are unchanged. Downloads work before, during, and
after migration. Do not manually move or delete the legacy folders; unreferenced
files in the old root-level `storage/app/flight-documents` are not migrated blindly.
No parser or frontend update is required.

### Completed flight assignment cards

The statistics API includes the owning roster assignment, engine start/shutdown,
signed delay minutes and reported duty duration in each row. Grouping uses the
report sync run's roster assignment, with its flight segment as a fallback; it does
not merge unrelated flights by date or number. Historical reports without a segment
can still share an assignment. Positive delays display red, negative deviations
green; missing or invalid values are not invented. The assignment card uses the
last available reported duty duration, never a sum of individual flight durations.
Clicking an individual flight opens only that flight’s times, fuel, notes and XLSX download. The assignment card retains the shared duty duration. These fields already exist in stored reports; updating backend and
frontend is sufficient, without a new parser deployment or database migration.

Duty duration recovery: older parsers read column H, but the export's G:H merged
cell stores the duty duration in G. The parser now reads the populated cell after
the row label; the backend also recovers it from preserved workbook cells on new
uploads, supporting older parser VMs. Run `php artisan migrate --force` after
backend deployment: migration `2026_10_26_000003` repairs existing normalized duty
values from stored JSON, without downloading XLSX again or changing retention.
The idempotent `php artisan flight-reports:repair-duty` command can also be run
manually. Empty source cells remain empty; formulas are not evaluated.

The individual statistics report dialog lists actual engine start, takeoff, landing
and shutdown in chronological order, with delay last. Delay codes and descriptions
appear immediately below the time block, before fuel. The report detail API derives
`data.delay_reasons` from the preserved workbook cell table headed «Причины задержки»
with «Код» and «Наименование» columns, including multiple reason rows. Existing
reports need no re-download, migration or parser update. Deploy backend and frontend
together; empty reason tables are omitted from the dialog.


### Persistent portal authentication failures

Portal authentication errors remain in `sync_runs` and the manual `/errors` history, but are excluded from administrator repeated-failure alerts, stale-roster alerts caused by authentication, and scheduled failure summaries. HTTP/API authorization errors, timeouts and server failures remain operational alerts.

`portal:notify-auth` runs every five minutes through the existing Laravel scheduler. It notifies the affected active user after at least **24 hours** and **5 consecutive portal authentication failures**, with no gap longer than **2 hours**. A successful sync on any VM, another type of failure, or an edit to portal login/password/status clears the incident. Results from workers using credentials from before an edit or attempts started before a newer success cannot restart it. Tracking begins with newly completed runs after deployment; historical failures do not trigger immediate messages.

One notice is sent per incident, preferring the user's enabled Telegram channel, with web push as fallback. Only linked accounts/subscribed devices are used; no administrator recipient is added. The message asks the user to check portal access and update their credentials without claiming the password is definitely wrong. Failed delivery retries after an hour while the incident is still current. Without an enabled channel, nothing is marked delivered. A new incident can notify again after recovery or a credentials edit.

Settings: `PARSER_AUTH_FAILURE_NOTIFY_HOURS=24`, `PARSER_AUTH_FAILURE_MIN_ATTEMPTS=5`, `PARSER_AUTH_FAILURE_MAX_GAP_HOURS=2`. Deploy the backend and run `php artisan migrate --force`. The existing `schedule:run` cron handles delivery; no additional cron entry is required.


### Internal API overhead and monitoring categories

Internal API tokens are authenticated from the database on every request, so
revocation and expiry still take effect immediately. Only the informational
`last_used_at` timestamp is updated at most once per minute per token, with a
conditional update to avoid duplicate writes from concurrent requests. This
timestamp may lag actual use by less than a minute.

Successful task heartbeats still renew both task and sync-run leases on every
request. Their routine log entries are disabled by default; set
`PARSER_LOG_HEARTBEATS=true` to enable a debug entry (the configured log level must
also allow debug). Rejected lease renewals keep their HTTP 409 response and emit
a warning. No heartbeat interval, retry policy or parser protocol changes.

`/load` and scheduled reports classify internal task heartbeats, partial results,
completion, parser logs and uploads separately. Old minute files retain their
previous combined category; totals are not counted twice. Warnings also have
fixed categories and a classified/total coverage count during rollout. These
metrics store neither raw warning messages nor request paths or credentials.
Deploy the backend and refresh cached configuration with `php artisan config:cache`
if configuration caching is used. No migration or parser update is required for
these changes. Compare complete periods after deployment; this reduces database
writes and routine logging, but the measured PHP CPU reduction must be verified.

### Updating OpenSky credentials

The profile has an OpenSky connection form at `/profile#opensky`. Authenticated active users with an existing connection can update their own portal login/password through `PATCH /api/account/portal-credentials`; password confirmation is required. Passwords retain leading/trailing spaces and are encrypted at rest. No password or ciphertext is returned in the account response. A save queues roster refresh immediately, or requests a follow-up when an older job is already running. It does not claim that the portal has accepted the new password. For accounts using portal credentials to sign in to OSCalendar, the newly saved credentials also become their OSCalendar login; separate local credentials remain unchanged.

Telegram password changes use the same updater and preserve the password exactly. Auth notices include the profile link and a Telegram button; push clicks open the same form. After OSCalendar login, the profile destination is retained. The profile URL uses `YOOKASSA_FRONTEND_URL` (the existing frontend setting), falling back to `APP_URL`.

Parser jobs include an opaque `credentials_version` derived from the randomized encrypted credential value and login. Updated parsers associate saved sessions with that revision, forcing a new portal login on each VM after a credential edit; legacy session files are reauthenticated once. No password hash is written to the session file. A page containing both a login form and logout text is rejected as an unsuccessful login. Deploy backend (including the auth-notification migration), parser, and frontend together for the complete flow.


### Personal flight time (Налёт)

Opening balances from prior employment are stored separately in `flight_time_opening_balances` (one row per user). The «Прошлая работа» dialog on `/flight-time` saves optional flight, airborne and night durations as nonnegative `H:MM` values, an optional nonnegative integer flight count and an optional `covered_until` date through `PATCH /api/flight-time/opening-balance`. This route requires the same active extended subscription or administrator access as the page and always writes only the authenticated user's balance; caller-supplied `user_id` is prohibited. Saving replaces values, so repeating a save does not add them again; clearing a duration removes that component. The date documents the historical coverage and does not trim portal rows. The flight-time response retains raw `portal_totals`, returns `opening_balance`, and adds the opening flight/night values and flight count to `all_time_totals`. Table rows, filtered/group totals, work time and XLSX statistics are unchanged. Omitting the optional `flights` field preserves an existing opening count for compatibility with older clients; explicit null clears it and zero is retained. The dashboard uses a single «Налёт» card for the combined flight-time total and does not show an extra empty airborne-time card. The separately supplied airborne opening value remains stored in the opening balance. Parser ingestion never writes these opening balances. Deploy backend, run `/opt/php/8.4/bin/php artisan migrate --force` and `/opt/php/8.4/bin/php artisan route:clear`, then deploy the frontend. No parser update is required.

For selected users, historical collection can be extended to January 2018. After deploying the backend and updated parsers on all workers, queue full past months with `/opt/php/8.4/bin/php artisan flight-time:backfill 9 2018-01 2019-12`. This creates 24 one-time monthly tasks for user 9 only, requires an active user and OpenSky connection, and preserves existing/completed tasks on repeated runs. It does not start collection synchronously or change the default all-user history start (2020) or rolling seven-day task. The receiver and parser accept dates from 2018; the frontend date picker allows selecting them. No migration is required for this extension.

`flight_time_entries` stores only personal OpenSky `nalet` rows, independently of XLSX flight reports. Each row retains its date, position within that date, nullable flight number, route/activity, flight assignment number (including leading zeros), nine nullable minute counts and the original thirteen cell values. Missing values stay distinct from zero. `(user_id, entry_date, row_position)` is unique; there is no source column. `portal_profiles.nalet_user_id` caches the employee ID discovered from the authenticated `butNal(ID)` button.

Run `php artisan migrate --force`, deploy the parser advertising `flight_time_v1`, and deploy the frontend. Run `php artisan flight-time:schedule` once to seed immediately; the existing scheduler also runs it hourly for newly active portal connections. No extra cron is needed. **Collection is enabled for every active user with an active Rossiya portal credential, independent of subscription and page access.** Seeding atomically creates a daily rolling task and one-time history tasks for each month from January 2020 up to the day before the first rolling week. That initial cutoff is frozen, so future scheduling never reimports completed history. Calendar boundaries use UTC. Daily refresh covers today and the preceding six days; history is completed once. Failed tasks remain retryable through the existing scheduler.

Workers receive explicit `date_from`/`date_to` parameters in `flight_time` jobs. Older workers cannot claim this task type. Only one flight-time job per user runs at a time. The daily task rediscovers the current employee ID from `/nalet/`; subsequent history jobs can reuse the cached ID and portal identity. Only the table associated with `.NaletTable` is parsed. Employee number, response interval, all thirteen columns, row values and all nine portal totals are verified before posting to `POST /api/internal/sync-runs/{run}/flight-time`. A cached identity mismatch causes one rediscovery. Portal reads have a 30-second timeout and the standard read-only retry behavior.

The receiver validates the active lease, task period, owner, identity, complete rows and totals before atomically replacing only the requested dates. Empty recognized snapshots clear only their interval. Invalid responses preserve existing data. Receipts are idempotent and a job cannot finish successfully before its snapshot is accepted. Portal totals and the receipt hash are retained in `sync_runs.stats`; deleting run history does not delete stored flight-time rows.

`GET /api/flight-time` and `/api/flight-time/metadata`, the `/flight-time` page and its sidebar link are available to active users with a current extended subscription and active administrators. Basic, expired, canceled or future subscriptions do not grant access; user ID 2 has no special exception. Each viewer sees only their own rows. Other users cannot bypass this with a direct URL or API request. The UI uses the report table/filter controls, grouped portal headers, persisted column selection, server-side pagination/filtering/sorting, month and field grouping, and totals over the complete filtered selection/group. Duration filters accept `H:MM` (or minute counts). No per-month loading status or last-sync timestamp is displayed.

The flight-time response also includes `all_time_totals`, calculated across the owner's entire imported history before applying any table date range, column filters, grouping or pagination. Summary cards above the table show actual flight time, actual night time, actual work time and completed flight count. Ground activity rows contribute their work time; a completed flight requires a nonempty flight number and a non-null actual flight duration. Planned-only flights do not increase that count. The table's `totals` and group totals still describe only its filtered selection. Deploy the backend and frontend together; no migration or parser update is needed.

Negative portal corrections are supported by migration `2026_11_03_000001_allow_signed_flight_time_minutes`: all nine duration columns become nullable signed integers. The receiver accepts signed minute values and still verifies their exact sums against the snapshot totals. When a row contains a negative duration, the parser requests that exact day separately and derives the correction as the daily total minus all nonnegative rows in the same column. For example, a reported daily total `08,20` minus `08,30` gives **-10 minutes**, regardless of the raw negative text. Daily rows and totals are verified first, then the corrected values are checked against the original period totals. The original period cell text remains in `source_payload`. API duration filters and frontend values use ordinary signed `H:MM`, so filtering by `-0:10` or `-10` minutes selects that correction. Summaries, filtered totals and groups include its negative contribution. Deploy backend → `/opt/php/8.4/bin/php artisan migrate --force` → frontend → updated parsers. Failed historical tasks remain retryable; no manual completion or removal of total validation is needed. Rolling this migration back is blocked while negative durations exist, to avoid converting stored values to unsigned integers.
