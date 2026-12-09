# std-ws — WebSocket-шлюз (Workerman)

- **Namespace:** `std\ws`
- **Путь:** `modules/std-ws`
- **Тип:** master
- **Зависимости:** `workerman/workerman`, отдельный redis (`redis_ws`), `std-logs`, ядро процессов.

## Назначение

Замена Pusher: свой WebSocket-шлюз на Workerman + доставка событий через отдельный redis. Публичный интерфейс **совпадает** с `clients-pusher\ChannelSvc`, поэтому прикладной код не меняется — переключение делает хелпер `pusher()`.

## Переключатель (наборы данных)

В `ewma-data-sets` создаётся категория `std-ws` с набором на каждое окружение:

```
std-ws:<env>:enabled   — выключатель для окружения (bool, по умолчанию false)
std-ws:<env>:path      — путь websocket на клиенте (по умолчанию /ws)
```

Порядок полей в наборе: `enabled`, затем `path`. Пример для `local`:

| поле | тип | значение |
|---|---|---|
| `enabled` | bool | `true` / `false` |
| `path` | string | `/ws` |

Поддерживается глобальный фолбэк `std-ws:enabled` / `std-ws:path`, если набора окружения нет.

**Хелпер `pusher()`** (`clients-pusher/-/src/helpers.php`):

```php
pusher($channel, $env) // std-ws включён → \std\ws\Svc, иначе → \clients\pusher\ChannelSvc
```

Оба класса реализуют один контракт: `subscribe()`, `trigger()`, `triggerOthers()`, `triggerSelf()`, `triggerSelfOthers()`, `triggerSelfTab()`, `disable()/enable()`, `sendTriggerRequest()`.

Инициализация наборов (идемпотентно):

```bash
./cli -j '["\\std\\ws app:initDataSets",{}]'
```

> Наборы создаются в БД текущего окружения. Для других окружений выполнить туда же (или перенести наборы штатным импортом data-sets).

## Архитектура

```
браузер ──wss──> host nginx /ws ──> ws-контейнер (Workerman, :8000)
                                        ▲
                                        │ redis list std-ws:events (RPOP)
                                        │
PHP (web) ── pusher()->trigger() ──> файловая очередь ──> queue-процесс ── LPUSH ──> redis-ws
```

- **PHP (web)**: `Svc` кладёт job в файловую очередь и (где применимо) вызывает `ewma.trigger` локально.
- **queue-процесс**: разбирает файл, публикует события в redis-ws (`LPUSH std-ws:events`).
- **ws-контейнер**: Workerman забирает события из redis (`RPOP`) и рассылает подписчикам канала.
- **клиент**: native WebSocket, фильтрует `self`/`tab` и вызывает `ewma.trigger`.

## Сервис `Svc` (`-/src/Svc.php`)

Синглтон на `(env, channel)`. Методы — как у `ChannelSvc`:

| Метод | Кому |
|---|---|
| `trigger` | все вкладки всех подписчиков (+ локально) |
| `triggerOthers` | все, кроме текущей вкладки |
| `triggerSelf` | все вкладки текущего пользователя (+ локально) |
| `triggerSelfOthers` | вкладки текущего пользователя, кроме текущей |
| `triggerSelfTab` | только текущая вкладка (локально) |

`subscribe()` подключает `-/js/main.js` и вызывает `subscribe` с `{path, self, channel, logEnabled}`.

## Транспорт (`-/src/Gateway.php`)

`Gateway::publish($channel, $tab, $self, $event, $data)` — `LPUSH` в `std-ws:events` redis-ws. Хост/порт — из конфига `redis_ws` (в docker компилируется в `<app>_<env>_redis-ws`).

## Очередь (`-/controllers/queue.php`)

- Файл `_protected('default.queue')`; `add($jobData, $env)` дописывает `[env, time, tab, self, channel, event, data]`.
- `handle()` — запускает процесс `:loop` (`proc()->pathLock()`), вход `sleep_ms/ttl/log`, pid в storage.
- `loop()` — читает файл, чистит, публикует через `Gateway`; просроченные по `ttl` (по умолчанию 10 c) отбрасываются.
- Управление: `pause/resume/togglePause/stop/toggleLog/getInfo`.

**Автоперезапуск:** в командном центре создаётся Call:

```
path: \std\ws queue:handle
cron_enabled: true
cron_schedule: * * * * *
```

`handle()` идемпотентен (`pathLock`): если процесс жив — второй не стартует; если упал — следующий запуск в течение минуты поднимет его.

В командном центре для этого есть набор кнопок (категория `std/ws/default`, по аналогии с `clients/pusher/default`):

| Кнопка | Путь |
|---|---|
| handle | `\std\ws queue:handle` (cron `* * * * *`) |
| stop | `\std\ws queue:stop` |
| pause/resume | `\std\ws queue:togglePause` |
| toggle log | `\std\ws queue:toggleLog` |
| get info | `\std\ws queue:getInfo` |

Создать/обновить набор (идемпотентно):

```bash
./cli -j '["\\std\\ws app:initCallCenterCalls",{}]'
```

## Шлюз (`-/controllers/main.php`)

`main:worker` запускает Workerman:

- websocket на `0.0.0.0:<ws.port>` (по умолчанию 8000, порт наружу не публикуется);
- клиент подключается `…/ws?channel=<channel>&self=<public key>`;
- мапа `channel → connections`, рассылка событий канала;
- события забираются из redis-списка таймером (20 мс);
- pid/log: `tmp/std-ws/workerman.pid`, `logs/std-ws/*.log`;
- перед `Worker::runAll()` подменяется `$argv` (иначе Workerman парсит аргументы `./cli`).

Запуск: `php ./cli -j '["\\std\\ws main:worker",{}]'` (так его стартует контейнер `ws`).

## Клиент (`-/js/main.js`)

`window.std_ws__main.subscribe(data)`:
- открывает `ws(s)://<host><path>?channel=…&self=…`;
- на сообщение: `(!self || self === мой) && tab !== текущая` → `ewma.trigger(event, data)`;
- при обрыве — переподключение через 2 с.

## Docker

| Сервис | Адрес | Порт внутри | Примечание |
|---|---|---|---|
| `ws` | `${NET_BASE}.${ADDR_WS}` | 8000 | образ `php74`, команда `main:worker` |
| `redis-ws` | `${NET_BASE}.${ADDR_REDIS_WS}` | 6379 | без персистентности (`--save "" --appendonly no`) |

Хостовый nginx (`local.conf`/`prod.conf`) проксирует `/ws` на `<NET_BASE>.8:8000` с Upgrade-заголовками. Порты наружу не публикуются.

Конфиг: `ws.port`, `redis_ws.host/port/db_index` (хост в docker вычисляется компилятором).

## Отладка

```bash
./cli -j '["\\std\\ws app:config",{}]'       # текущие настройки (enabled/path)
./cli -j '["\\std\\ws app:mode",{}]'         # куда ведёт pusher()
./cli -j '["\\std\\ws app:testClient",{}]'   # сквозная проверка: подключение + событие + кадр
./cli -j '["\\std\\ws app:testTrigger",{}]'  # только отправить тестовое событие
```

`app:testClient` — самый простой способ проверить всё сразу: подключается к шлюзу как клиент, отправляет событие через `pusher()` и возвращает полученный кадр.

Проверка в браузере (любая страница `td3.fw` → DevTools → Console):

```js
const ws = new WebSocket('ws://td3.fw/ws?channel=test&self=abc');
ws.onmessage = e => console.log('WS', e.data);
```

затем в терминале:

```bash
./cli -j '["\\std\\ws app:testTrigger",{"channel":"test","event":"hello"}]'
```

В консоли появится `WS {"tab":...,"event":"hello",...}`. Если кадра нет — не запущена очередь (`queue:handle`).

## Ограничения

- Шлюз — **один процесс** (`count = 1`), события забираются из redis-списка; для нескольких WS-воркеров нужен pub/sub (сейчас не реализован).
- redis-ws **без персистентности**: события, не доставленные шлюзу, теряются (очередь и TTL частично компенсируют).
- Файловая очередь: `loop()` читает и очищает файл — при падении между чтением и публикацией часть джобов может потеряться.
- `ws`-контейнер стартует раньше MySQL и может упасть на boot — спасает `restart: always`.
- Каналы публичные (без auth/presence), как и в Pusher-режиме.

## Раскатка

- Реализовано и включено **только на `local`** (`std-ws:local:enabled = true`).
- Серверы (`dev`/`crm`/`prod`) пока работают через **Pusher**; для них `std-ws:<env>:enabled = false`, сервисы `ws`/`redis-ws` не поднимались.
- Порядок включения окружения: `enabled = true` в наборах данных → `docker compose up -d` (сервисы `ws`/`redis-ws`) → хостовый nginx (`/ws`) → запуск очереди (`queue:handle` по cron).
- Подробнее о планах — [`ROADMAP.md`](../../app/ROADMAP.md).

## Связанные документы

- [clients-pusher](../clients-pusher/README.md) — Pusher-режим и переключатель.
- [ewma-data-sets](../ewma-data-sets/README.md) — где лежат настройки.
- [ewma-call-center](../ewma-call-center/README.md) — cron-вызов очереди.
- [Деплой](../../app/deployment.md) — сервисы `ws`/`redis-ws`, nginx `/ws`.
- [Система процессов](../../architecture/processes.md) — `proc`, `pathLock`.
