<?php namespace std\ws\controllers;

/**
 * Служебные операции std-ws.
 *
 * app:initDataSets — идемпотентно создаёт в наборах данных категорию std-ws
 * и наборы на каждое окружение: { enabled: false, path: '/ws' }.
 */
class App extends \Controller
{
    /**
     * Текущие настройки std-ws (из наборов данных).
     */
    public function config()
    {
        return \std\ws\Config::get();
    }

    /**
     * Куда сейчас ведёт хелпер pusher() — std-ws или clients-pusher.
     */
    public function mode()
    {
        return get_class(pusher());
    }

    /**
     * Проверка подписки: какие js подключаются для pusher()->subscribe().
     */
    public function testSubscribe()
    {
        pusher($this->data('channel') ?: 'test')->subscribe();

        return [
            'hrefs'        => $this->app->js->getHrefs(),
            'instructions' => $this->app->js->getInstructions(),
        ];
    }

    /**
     * Сквозная проверка: подключиться к шлюзу как клиент, отправить событие
     * через pusher() и дождаться кадра. Один вызов проверяет весь путь.
     */
    public function testClient()
    {
        $channel = $this->data('channel') ?: 'test';
        $event = $this->data('event') ?: 'test-event';

        $ws = $this->app->getConfig('ws') ?: [];
        $host = ap($ws, 'host') ?: '127.0.0.1';
        $port = (int)(ap($ws, 'port') ?: 8000);

        $fp = @fsockopen($host, $port, $errno, $errstr, 3);

        if (!$fp) {
            return ['error' => 'connect ' . $host . ':' . $port . ' — ' . $errstr];
        }

        $key = base64_encode(random_bytes(16));

        fwrite($fp, 'GET /ws?channel=' . rawurlencode($channel) . '&self=selftest HTTP/1.1' . "\r\n"
            . 'Host: ' . $host . "\r\n"
            . 'Upgrade: websocket' . "\r\n"
            . 'Connection: Upgrade' . "\r\n"
            . 'Sec-WebSocket-Key: ' . $key . "\r\n"
            . 'Sec-WebSocket-Version: 13' . "\r\n\r\n");

        stream_set_timeout($fp, 5);

        $handshake = fread($fp, 4096);

        if (false === strpos($handshake, '101')) {
            fclose($fp);

            return [
                'handshake' => false,
                'response'  => substr($handshake, 0, 200),
            ];
        }

        pusher($channel)->trigger($event, ['x' => 1]);

        $frame = fread($fp, 4096);

        fclose($fp);

        if ('' === $frame || false === $frame) {
            return [
                'handshake' => true,
                'frame'     => false,
                'hint'      => 'нет кадра: очередь не запущена? выполните queue:handle',
            ];
        }

        $len = ord($frame[1]) & 127;

        if (126 === $len) {
            $payload = substr($frame, 4);
        } elseif (127 === $len) {
            $payload = substr($frame, 10);
        } else {
            $payload = substr($frame, 2);
        }

        return [
            'handshake' => true,
            'frame'     => $payload,
        ];
    }

    /**
     * Отладочная отправка события через pusher() (проверка очереди/шлюза).
     */
    public function testTrigger()
    {
        pusher($this->data('channel') ?: 'test')->trigger($this->data('event') ?: 'hello', [
            'x' => 1,
        ]);

        return 'sent';
    }

    /**
     * Идемпотентно создаёт Call в командном центре для автоподъёма очереди
     * (cron раз в минуту; handle() не запустит второй процесс из-за pathLock).
     */
    public function initCallCenterCalls()
    {
        $rootCat = \ewma\callCenter\models\Cat::where('parent_id', 0)->first();

        if (!$rootCat) {
            $rootCat = \ewma\callCenter\models\Cat::create(['parent_id' => 0]);
        }

        $stdCat = $this->ensureCallCat($rootCat, 'std');
        $wsCat = $this->ensureCallCat($stdCat, 'ws');
        $defaultCat = $this->ensureCallCat($wsCat, 'default');

        $callsSettings = [
            ['handle', '\std\ws queue:handle', true],
            ['stop', '\std\ws queue:stop', false],
            ['pause/resume', '\std\ws queue:togglePause', false],
            ['toggle log', '\std\ws queue:toggleLog', false],
            ['get info', '\std\ws queue:getInfo', false],
        ];

        $position = 0;
        $report = [];

        foreach ($callsSettings as [$name, $path, $cronEnabled]) {
            $position += 10;

            $call = \ewma\callCenter\models\Call::where('cat_id', $defaultCat->id)->where('path', $path)->first();

            if (!$call) {
                $call = \ewma\callCenter\models\Call::create([
                                                                 'cat_id' => $defaultCat->id,
                                                                 'path'   => $path,
                                                             ]);
            }

            $call->name = $name;
            $call->position = $position;
            $call->cron_enabled = $cronEnabled;

            if ($cronEnabled) {
                $call->cron_schedule = '* * * * *';
            }

            $call->save();

            $report[] = [
                'id'   => $call->id,
                'name' => $name,
                'path' => $path,
                'cron' => $cronEnabled,
            ];
        }

        // убрать старый одиночный Call из корня (создавался initCallCenterCall)
        \ewma\callCenter\models\Call::where('cat_id', 0)->where('path', '\std\ws queue:handle')->delete();

        return [
            'cat'   => $defaultCat->id . ' std/ws/default',
            'calls' => $report,
        ];
    }

    /**
     * @return \ewma\callCenter\models\Cat
     */
    private function ensureCallCat(\ewma\callCenter\models\Cat $parent, $name)
    {
        $cat = \ewma\callCenter\models\Cat::where('parent_id', $parent->id)->where('name', $name)->first();

        if (!$cat) {
            $cat = \ewma\callCenter\models\Cat::create([
                                                            'parent_id' => $parent->id,
                                                            'name'      => $name,
                                                        ]);
        }

        return $cat;
    }

    public function initCallCenterCall()
    {
        return $this->initCallCenterCalls();
    }

    public function initDataSets()
    {
        $rootCat = \ewma\dataSets\models\Cat::where('parent_id', 0)->first();

        if (!$rootCat) {
            $rootCat = \ewma\dataSets\models\Cat::create(['parent_id' => 0]);
        }

        $cat = \ewma\dataSets\models\Cat::where('parent_id', $rootCat->id)->where('name', 'std-ws')->first();

        if (!$cat) {
            $cat = \ewma\dataSets\models\Cat::create([
                                                          'parent_id' => $rootCat->id,
                                                          'name'      => 'std-ws',
                                                      ]);
        }

        dataSets()->updatePaths($cat);

        $report = [];

        foreach (['local', 'dev', 'crm', 'prod'] as $env) {
            $set = \ewma\dataSets\models\Set::where('cat_id', $cat->id)->where('name', $env)->first();

            if (!$set) {
                $set = $cat->sets()->create(['name' => $env]);
            }

            $set->data = j_([
                [
                    'path' => 'enabled',
                    'data' => [
                        'type'  => 'bool',
                        'value' => [
                            'string' => '',
                            'bool'   => false,
                            'data'   => [],
                        ],
                    ],
                ],
                [
                    'path' => 'path',
                    'data' => [
                        'type'  => 'string',
                        'value' => [
                            'string' => '/ws',
                            'bool'   => false,
                            'data'   => [],
                        ],
                    ],
                ],
            ]);

            $set->save();

            $report[] = $env;
        }

        dataSets()->updatePaths($cat);

        return [
            'cat'  => $cat->id . ' ' . $cat->path,
            'sets' => $report,
        ];
    }
}
