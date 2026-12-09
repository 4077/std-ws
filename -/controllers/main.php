<?php namespace std\ws\controllers;

use Workerman\Worker;
use Workerman\Timer;

/**
 * Шлюз std-ws: Workerman websocket + разбор очереди из redis_ws.
 *
 * Запуск (в контейнере ws): php ./cli -j '["\\std\\ws main:worker",{}]'
 *
 * Клиент подключается: ws(s)://<host>/ws?channel=<channel>&self=<session public key>
 * События приходят из redis-списка std-ws:events (LPUSH из std\ws\Gateway).
 */
class Main extends \Controller
{
    public function worker()
    {
        $wsConfig = $this->app->getConfig('ws');
        $port = (int)(ap($wsConfig, 'port') ?: 8000);

        $pidDir = abs_path('tmp/std-ws');
        mdir($pidDir);
        mdir(abs_path('logs/std-ws'));

        Worker::$pidFile = $pidDir . '/workerman.pid';
        Worker::$logFile = abs_path('logs/std-ws/workerman.log');
        Worker::$stdoutFile = abs_path('logs/std-ws/stdout.log');
        Worker::$daemonize = false;

        $channels = [];

        $worker = new Worker('websocket://0.0.0.0:' . $port);
        $worker->name = 'std-ws-gateway';
        $worker->count = 1;

        $worker->onWebSocketConnect = function ($connection, $httpHeader) use (&$channels) {
            $channel = $_GET['channel'] ?? 'default';
            $self = $_GET['self'] ?? '';

            $connection->stdWsChannel = $channel;
            $connection->stdWsSelf = $self;

            $channels[$channel][$connection->id] = $connection;

            $this->log('connect #' . $connection->id . ' channel=' . $channel);
        };

        $worker->onClose = function ($connection) use (&$channels) {
            $channel = $connection->stdWsChannel ?? null;

            if (null !== $channel && isset($channels[$channel][$connection->id])) {
                unset($channels[$channel][$connection->id]);

                if (empty($channels[$channel])) {
                    unset($channels[$channel]);
                }
            }

            $this->log('close #' . $connection->id);
        };

        $worker->onWorkerStart = function ($worker) use (&$channels) {
            $redis = $this->createRedis();

            Timer::add(0.02, function () use (&$channels, &$redis) {
                if (!$redis) {
                    $redis = $this->createRedis();

                    if (!$redis) {
                        return;
                    }
                }

                try {
                    for ($i = 0; $i < 200; $i++) {
                        $raw = $redis->rPop(\std\ws\Gateway::EVENTS_KEY);

                        if (false === $raw || null === $raw) {
                            break;
                        }

                        $payload = _j($raw);

                        if (!$payload) {
                            continue;
                        }

                        $channel = $payload['channel'] ?? 'default';

                        if (empty($channels[$channel])) {
                            continue;
                        }

                        $message = j_([
                            'tab'   => $payload['tab'] ?? null,
                            'self'  => $payload['self'] ?? false,
                            'event' => $payload['event'] ?? '',
                            'data'  => $payload['data'] ?? [],
                        ]);

                        foreach ($channels[$channel] as $connection) {
                            $connection->send($message);
                        }
                    }
                } catch (\Throwable $exception) {
                    $this->log('redis error: ' . $exception->getMessage());

                    $redis = null;
                }
            });
        };

        $this->log('gateway starting on port ' . $port);

        // Workerman парсит $argv (start/stop/...), а ./cli передаёт свои аргументы.
        global $argv;
        $argv = ['std-ws', 'start'];

        Worker::runAll();
    }

    /**
     * @return \Redis|null
     */
    private function createRedis()
    {
        $config = $this->app->getConfig('redis_ws');

        try {
            $redis = new \Redis;

            $redis->connect(ap($config, 'host') ?: '127.0.0.1', (int)(ap($config, 'port') ?: 6379), 1.0);
            $redis->select((int)(ap($config, 'db_index') ?: 0));

            return $redis;
        } catch (\Throwable $exception) {
            $this->log('redis connect error: ' . $exception->getMessage());

            return null;
        }
    }
}
