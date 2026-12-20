<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue;

use yii\base;
use yii\db;
use yii\di;
use yii\queue;

/**
 * Holds the jobs pushed while a database transaction is open, and pushes them once it commits.
 * A rollback discards them, so a worker never gets a job for rows that are not committed (or never will be).
 *
 * ```php
 * AfterCommit::hold(drop: [RefreshJob::class]);
 * ```
 *
 * Opt-in for a scope: it detaches itself when the outermost transaction commits or rolls back.
 * - A held push returns `null` instead of the message id.
 * - A savepoint rolled back inside the transaction fires no event: jobs pushed within it are still pushed on commit.
 * - If commit fails without an event, detach before the next push. The next outer transaction clears stale jobs.
 *
 * With `dropUntilDetached`, the `drop` filter stays after the transaction ends, until {@see detach()}: it also
 * catches jobs that other components push from their own commit handlers, after this one has detached (see README).
 */
final class AfterCommit
{
    /** @var queue\PushEvent[] */
    private array $held = [];

    private bool $holding = true;

    /** @var \WeakReference<base\Event>|null */
    private ?\WeakReference $committing = null;

    private readonly \Closure $onPush;
    private readonly \Closure $onCommitted;
    private readonly \Closure $onCommit;
    private readonly \Closure $onDiscard;

    /**
     * @param class-string[] $drop
     */
    private function __construct(
        private readonly queue\Queue $queue,
        private readonly db\Connection $db,
        private readonly array $drop,
        private readonly bool $dropUntilDetached,
    ) {
        $this->onPush = $this->capture(...);
        $this->onCommitted = $this->markCommitted(...);
        $this->onCommit = $this->release(...);
        $this->onDiscard = $this->discardIfStale(...);
    }

    /**
     * @param class-string[] $drop jobs that are not pushed at all, e.g. ones the caller does itself
     * @param bool $dropUntilDetached keep dropping `drop` jobs after the transaction ends, until detach()
     * @throws base\InvalidCallException when there is no active transaction
     */
    public static function hold(
        array $drop = [],
        queue\Queue|string|array $queue = 'queue',
        db\Connection|string|array $db = 'db',
        bool $dropUntilDetached = false,
    ): self {
        /** @var queue\Queue $queue */
        $queue = di\Instance::ensure($queue, queue\Queue::class);
        /** @var db\Connection $db */
        $db = di\Instance::ensure($db, db\Connection::class);
        if ($db->getTransaction()?->getIsActive() !== true) {
            throw new base\InvalidCallException('Jobs can be held only while a transaction is active.');
        }

        $self = new self($queue, $db, $drop, $dropUntilDetached);
        $queue->on(queue\Queue::EVENT_BEFORE_PUSH, $self->onPush);
        $db->on(db\Connection::EVENT_COMMIT_TRANSACTION, $self->onCommitted, null, false);
        $db->on(db\Connection::EVENT_COMMIT_TRANSACTION, $self->onCommit);
        $db->on(db\Connection::EVENT_ROLLBACK_TRANSACTION, $self->onDiscard);
        $db->on(db\Connection::EVENT_BEGIN_TRANSACTION, $self->onDiscard);

        return $self;
    }

    /**
     * Stops holding and dropping. Jobs still held, while the transaction is open, are discarded.
     */
    public function detach(): void
    {
        $this->stopHolding();
        $this->queue->off(queue\Queue::EVENT_BEFORE_PUSH, $this->onPush);
    }

    private function capture(queue\PushEvent $event): void
    {
        foreach ($this->drop as $class) {
            if ($event->job instanceof $class) {
                $event->handled = true;
                return;
            }
        }
        if ($this->holding) {
            $event->handled = true;
            $this->held[] = $event;
        }
    }

    // Earlier commit handlers can open another transaction on this connection.
    // Keep the original event identity without extending its lifetime if delivery is interrupted.
    private function markCommitted(base\Event $event): void
    {
        if ($this->committing?->get() === null) {
            $this->committing = \WeakReference::create($event);
        }
    }

    private function discardIfStale(): void
    {
        if ($this->committing?->get() === null) {
            $this->discard();
        }
    }

    private function release(base\Event $commit): void
    {
        if ($this->committing?->get() !== $commit) {
            return;
        }

        $held = $this->held;
        $this->discard();
        foreach ($held as $event) {
            $queue = $this->queue->ttr($event->ttr)->delay($event->delay);
            if ($event->priority !== null) {
                $queue->priority($event->priority);
            }
            $queue->push($event->job);
        }
    }

    /**
     * The transaction ended: stop holding, and stop dropping too unless asked to keep it.
     */
    private function discard(): void
    {
        if ($this->dropUntilDetached) {
            $this->stopHolding();
        } else {
            $this->detach();
        }
    }

    private function stopHolding(): void
    {
        $this->holding = false;
        $this->held = [];
        $this->db->off(db\Connection::EVENT_COMMIT_TRANSACTION, $this->onCommitted);
        $this->db->off(db\Connection::EVENT_COMMIT_TRANSACTION, $this->onCommit);
        $this->db->off(db\Connection::EVENT_ROLLBACK_TRANSACTION, $this->onDiscard);
        $this->db->off(db\Connection::EVENT_BEGIN_TRANSACTION, $this->onDiscard);
    }
}
