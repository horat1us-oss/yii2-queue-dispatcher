<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue;

use yii\base;
use yii\db;
use yii\di;
use yii\queue;

/**
 * Pushes jobs after the outermost transaction commits, once per job.
 * For components that ask for the same job several times in one transaction: a model saved twice,
 * or several models whose changes affect one export.
 *
 * Register it as a singleton, so every caller shares the pending jobs:
 *
 * ```php
 * \Yii::$container->setSingleton(Dispatcher::class);
 * \Yii::$container->get(Dispatcher::class)->push(new ExportJob(['id' => $model->id]), $model::getDb());
 * ```
 *
 * - Its commit handler is attached first, so an {@see AfterCommit} hold still sees these pushes: it holds them,
 *   and drops the ones listed in `drop`.
 * - A failed push is logged, not thrown: the commit event fires after COMMIT, so an exception would reach a caller
 *   whose data is already saved, and skip the other pending jobs.
 * - A savepoint rolled back inside the transaction fires no event: jobs pushed within it are still pushed on commit.
 */
class Dispatcher extends base\BaseObject
{
    /** @var string|array|queue\Queue */
    public $queue = 'queue';

    /**
     * Seconds a job pushed outside a transaction waits before it runs, e.g. while the save that pushed it
     * may still be followed by other writes. Needs a queue driver with delayed jobs (redis, db, file, beanstalk, sqs):
     * amqp, gearman and stomp throw NotSupportedException.
     */
    public int $delay = 0;

    /**
     * @var \WeakMap<db\Connection, array<string, queue\JobInterface>> pending jobs by connection;
     * weak, so a connection dropped after a failed commit takes its jobs along instead of passing them on
     */
    private \WeakMap $pending;

    private readonly \Closure $onCommit;
    private readonly \Closure $onDiscard;

    public function __construct($config = [])
    {
        $this->pending = new \WeakMap();
        // the same closures are passed to on() and off(): off() removes only an identical handler
        $this->onCommit = $this->flush(...);
        $this->onDiscard = $this->discard(...);
        parent::__construct($config);
    }

    /**
     * Pushes the job once the outermost transaction of `$db` commits, or now (with {@see $delay}) when there is none.
     * Jobs with the same serialization are pushed once.
     * The job is dropped if that transaction rolls back, or ends without either event
     * (e.g. the commit itself fails, or the connection closes): the next outermost begin discards it.
     */
    public function push(queue\JobInterface $job, db\Connection $db): void
    {
        if ($db->getTransaction()?->getIsActive() !== true) {
            $this->send($job, $this->delay);
            return;
        }

        if (!isset($this->pending[$db])) {
            $this->pending[$db] = [];
            $db->on(db\Connection::EVENT_COMMIT_TRANSACTION, $this->onCommit, null, false);
            $db->on(db\Connection::EVENT_ROLLBACK_TRANSACTION, $this->onDiscard);
            $db->on(db\Connection::EVENT_BEGIN_TRANSACTION, $this->onDiscard);
        }
        $jobs = $this->pending[$db];
        $jobs[serialize($job)] = $job;
        $this->pending[$db] = $jobs;
    }

    /**
     * Drops a job still waiting for the commit of the transaction of `$db`.
     *
     * @return bool whether it was waiting
     */
    public function cancel(queue\JobInterface $job, db\Connection $db): bool
    {
        $jobs = $this->pending[$db] ?? [];
        $key = serialize($job);
        if (!array_key_exists($key, $jobs)) {
            return false;
        }
        unset($jobs[$key]);
        $this->pending[$db] = $jobs;
        return true;
    }

    private function flush(base\Event $event): void
    {
        foreach ($this->take($event->sender) as $job) {
            $this->send($job);
        }
    }

    /**
     * Rollback, or the begin of the next outermost transaction after one that ended without an event.
     */
    private function discard(base\Event $event): void
    {
        $this->take($event->sender);
    }

    /**
     * @return queue\JobInterface[]
     */
    private function take(db\Connection $db): array
    {
        $db->off(db\Connection::EVENT_COMMIT_TRANSACTION, $this->onCommit);
        $db->off(db\Connection::EVENT_ROLLBACK_TRANSACTION, $this->onDiscard);
        $db->off(db\Connection::EVENT_BEGIN_TRANSACTION, $this->onDiscard);

        $jobs = $this->pending[$db] ?? [];
        unset($this->pending[$db]);
        return array_values($jobs);
    }

    private function send(queue\JobInterface $job, int $delay = 0): void
    {
        try {
            /** @var queue\Queue $queue */
            $queue = di\Instance::ensure($this->queue, queue\Queue::class);
            $queue->delay($delay)->push($job);
        } catch (\Throwable $exception) {
            \Yii::error(
                'Failed to push ' . get_class($job) . ': ' . $exception->getMessage() . PHP_EOL . $exception,
                static::class,
            );
        }
    }
}
