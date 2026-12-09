<?php namespace std\ws;

/**
 * Канал std-ws. Публичный интерфейс совпадает с clients-pusher\ChannelSvc,
 * чтобы хелпер pusher() мог переключаться между транспортами.
 */
class Svc
{
    public static $instances = [];

    /**
     * @return \std\ws\Svc
     */
    public static function getInstance($channel, $env = false)
    {
        if (!$env) {
            $env = app()->getEnvName();
        }

        if (!isset(static::$instances[$env][$channel])) {
            static::$instances[$env][$channel] = new self($channel, $env);
        }

        return static::$instances[$env][$channel];
    }

    public static function isEnabled($env = false)
    {
        return Config::isEnabled($env);
    }

    private $channel;

    private $env;

    private $queueController;

    private $log;

    private $enabled = true;

    public function __construct($channel, $env)
    {
        $this->channel = $channel;
        $this->env = $env;

        $this->queueController = appc('\std\ws queue');
        $this->log = \std\log('std/ws');
    }

    public function disable()
    {
        $this->enabled = false;
    }

    public function enable()
    {
        $this->enabled = true;
    }

    public function subscribe()
    {
        $appc = appc();

        $appc->js('\std\ws~');
        $appc->js('\std\ws~:.subscribe', [
            'path'       => Config::getPath($this->env),
            'self'       => app()->session->getPublicKey(),
            'channel'    => $this->channel,
            'logEnabled' => false,
        ]);
    }

    /**
     * Все вкладки всех подписчиков
     */
    public function trigger($event, $data = [])
    {
        $this->push($event, $data, false);

        appc()->jsCall('ewma.trigger', $event, $data);
    }

    /**
     * Все вкладки всех подписчиков кроме текущей
     */
    public function triggerOthers($event, $data = [])
    {
        $this->push($event, $data, false);
    }

    /**
     * Все вкладки текущего пользователя
     */
    public function triggerSelf($event, $data = [])
    {
        $this->push($event, $data, app()->session->getPublicKey());

        appc()->jsCall('ewma.trigger', $event, $data);
    }

    /**
     * Текущая вкладка текущего пользователя
     */
    public function triggerSelfTab($event, $data = [])
    {
        appc()->jsCall('ewma.trigger', $event, $data);
    }

    /**
     * Все вкладки текущего подписчика кроме текущей
     */
    public function triggerSelfOthers($event, $data = [])
    {
        $this->push($event, $data, app()->session->getPublicKey());
    }

    private function push($event, $data, $self)
    {
        if (!$this->enabled) {
            return;
        }

        $this->queueController->add([
            'tab'     => app()->tab,
            'self'    => $self,
            'channel' => $this->channel,
            'event'   => $event,
            'data'    => $data,
        ], $this->env);
    }

    public function sendTriggerRequest($tab, $self, $event, $data = [])
    {
        $this->log->row($this->env . ' ' . $this->channel . ':' . $event);

        return Gateway::publish($this->channel, $tab, $self, $event, $data);
    }
}
