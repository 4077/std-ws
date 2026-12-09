<?php namespace std\ws\controllers;

/**
 * Очередь std-ws: события складываются в файл, отдельный процесс разгребает
 * и публикует в redis_ws (std\ws\Gateway).
 *
 * Запуск процесса: \std\ws queue:handle (через командный центр по cron).
 * Если процесс упал — повторный handle (раз в минуту) поднимет его снова
 * (pathLock не даст запустить второй экземпляр).
 */
class Queue extends \Controller
{
    private $queueFilePath;

    public function __create()
    {
        $this->initFiles();
    }

    private function initFiles()
    {
        $this->queueFilePath = $this->_protected('default.queue');

        if (!file_exists($this->queueFilePath)) {
            write($this->queueFilePath);
        }
    }

    public function handle()
    {
        $d = $this->d('|', [
            'log' => false,
        ]);

        $input = [
            'sleep_ms' => $this->data('sleep_ms') ?? 100,
            'ttl'      => $this->data('ttl') ?? 10,
            'log'      => $d['log'],
        ];

        $process = $this->proc(':loop|')->pathLock()->run($input);

        if ($process) {
            $this->d(':pid|', $process->getPid(), RR);

            return [
                'time' => dt(),
                'pid'  => $process->getPid(),
            ];
        }
    }

    public function loop()
    {
        $process = process();

        $log = \std\log('std/ws/queue');

        $process->outputRR('nothing happened');

        $totalIterations = 0;
        $totalJobsCount = 0;
        $expiresCount = 0;

        $processInput = $process->_input();

        while (true) {
            if (true === $process->handleIteration($processInput['sleep_ms'])) {
                break;
            }

            $processInput = $process->_input();

            aa($processInput, [
                'sleep_ms' => 10,
                'ttl'      => 10,
                'log'      => false,
            ]);

            $ttl = $processInput['ttl'];

            $jobs = file($this->queueFilePath);

            write($this->queueFilePath, '');

            if ($jobsCount = count($jobs)) {
                foreach ($jobs as $job) {
                    $jobData = _j($job);

                    if (!$jobData) {
                        continue;
                    }

                    [$env, $time, $tab, $self, $channel, $event, $data] = $jobData;

                    $tte = $time + $ttl - time();

                    if ($tte >= 0) {
                        \std\ws\Gateway::publish($channel, $tab, $self, $event, $data);
                    } else {
                        $expiresCount++;
                    }

                    if ($processInput['log']) {
                        $this->log('env: ' . $env . ', channel: ' . $channel . ', tab: ' . $tab . ($self ? ', session: ' . $self : '') . ', ttl: ' . $ttl . ', tte: ' . $tte);
                        $this->log(($tte >= 0 ? '>>> ' : 'EXPIRED ') . $event . ' ' . j_($data));
                        $this->log();
                    }
                }

                $totalJobsCount += $jobsCount;

                $totalIterations++;

                $process->outputRR([
                                       'iterations'    => $totalIterations,
                                       'jobs count'    => $totalJobsCount,
                                       'expires count' => $expiresCount,
                                   ]);

                $log->row('i: ' . $totalIterations . ', j: +' . $jobsCount . ' (' . $totalJobsCount . '), e: ' . $expiresCount);
            }
        }
    }

    private function openInstanceProcess()
    {
        $pid = $this->d(':pid|');

        return $this->app->processDispatcher->open($pid);
    }

    public function pause()
    {
        if ($process = $this->openInstanceProcess()) {
            $process->pause();
        } else {
            return 'not running';
        }
    }

    public function resume()
    {
        if ($process = $this->openInstanceProcess()) {
            $process->resume();
        } else {
            return 'not running';
        }
    }

    public function togglePause()
    {
        if ($process = $this->openInstanceProcess()) {
            $paused = $process->togglePause();

            return $paused ? 'paused' : 'resumed';
        } else {
            return 'not running';
        }
    }

    public function stop()
    {
        if ($process = $this->openInstanceProcess()) {
            $process->break();

            return [
                'time' => dt(),
            ];
        } else {
            return 'not running';
        }
    }

    public function toggleLog()
    {
        if ($process = $this->openInstanceProcess()) {
            $log = &$this->d(':log|');

            invert($log);

            $process->inputRA(['log' => $log]);

            return 'log ' . ($log ? 'enabled' : 'disabled');
        } else {
            return 'not running';
        }
    }

    public function getInfo()
    {
        if ($process = $this->openInstanceProcess()) {
            return $process->_output();
        } else {
            return 'not running';
        }
    }

    public function add($jobData, $env)
    {
        $job = [$env, time(), $jobData['tab'], $jobData['self'], $jobData['channel'], $jobData['event'], $jobData['data']];

        $queueFile = fopen($this->queueFilePath, 'a+');

        fwrite($queueFile, j_($job) . PHP_EOL);
        fclose($queueFile);
    }
}
