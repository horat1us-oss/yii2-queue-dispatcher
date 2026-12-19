<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue\Tests;

use yii\queue\Queue;

final class RecordingQueue extends Queue
{
    public array $ids = [];
    public array $options = [];
    public ?int $failOn = null;

    protected function pushMessage($message, $ttr, $delay, $priority): int
    {
        $job = $this->serializer->unserialize($message);
        if ($job->id === $this->failOn) {
            throw new \RuntimeException('Queue unavailable');
        }
        $this->ids[] = $job->id;
        $this->options[] = [$ttr, $delay, $priority];
        return count($this->ids);
    }

    public function status($id): int
    {
        throw new \LogicException('Status is unavailable.');
    }
}
