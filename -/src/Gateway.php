<?php namespace std\ws;

/**
 * Транспорт «очередь → шлюз» через отдельный redis (redis_ws).
 *
 * Событие кладётся в список std-ws:events (LPUSH), шлюз (Workerman)
 * забирает его (RPOP) и рассылает подписчикам канала.
 */
class Gateway
{
    const EVENTS_KEY = 'std-ws:events';

    public static function publish($channel, $tab, $self, $event, $data = [])
    {
        $config = app()->getConfig('redis_ws');

        $host = ap($config, 'host') ?: '127.0.0.1';
        $port = (int)(ap($config, 'port') ?: 6379);
        $index = (int)(ap($config, 'db_index') ?: 0);

        try {
            $redis = new \Redis;

            $redis->connect($host, $port, 1.0);
            $redis->select($index);

            $redis->lPush(self::EVENTS_KEY, j_([
                'channel' => $channel,
                'tab'     => $tab,
                'self'    => $self,
                'event'   => $event,
                'data'    => $data,
            ]));

            $redis->close();

            return true;
        } catch (\Throwable $exception) {
            \std\log('std/ws')->row('\white,red; gateway publish error \; ' . $exception->getMessage());

            return false;
        }
    }
}
