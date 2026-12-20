<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue\Tests;

use yii\queue\JobInterface;

final readonly class Job implements JobInterface
{
    public function __construct(public int $id) {}

    public function execute($queue): void {}
}
