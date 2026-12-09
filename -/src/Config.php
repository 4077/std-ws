<?php namespace std\ws;

/**
 * Настройки std-ws из наборов данных (ewma-data-sets).
 *
 * Ожидаемая структура (категория std-ws, набор на каждое окружение):
 *   std-ws:<env>:enabled  — выключатель для окружения (bool)
 *   std-ws:<env>:path     — путь websocket на клиенте (по умолчанию /ws)
 *
 * Для обратной совместимости поддерживается глобальный std-ws:enabled / std-ws:path.
 */
class Config
{
    private static $cache = [];

    public static function get($env = null)
    {
        if (!$env) {
            $env = app()->getEnvName();
        }

        if (!isset(static::$cache[$env])) {
            $enabled = dataSets()->get('std-ws:' . $env . ':enabled');

            if (null === $enabled) {
                $enabled = dataSets()->get('std-ws:enabled');
            }

            $path = dataSets()->get('std-ws:' . $env . ':path');

            if (!$path) {
                $path = dataSets()->get('std-ws:path');
            }

            static::$cache[$env] = [
                'enabled' => (bool)$enabled,
                'path'    => $path ?: '/ws',
            ];
        }

        return static::$cache[$env];
    }

    public static function isEnabled($env = null)
    {
        $config = static::get($env);

        return $config['enabled'];
    }

    public static function getPath($env = null)
    {
        $config = static::get($env);

        return $config['path'];
    }

    public static function reset()
    {
        static::$cache = [];
    }
}
