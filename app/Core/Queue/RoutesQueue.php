<?php

namespace App\Core\Queue;

/**
 * ADR-973 — the only way a job, notification or listener chooses its queue : the queue and the connection of its
 * execution profile together (QueueTopology). A bare onQueue() is refused by Adr973QueueTopologyTest.
 */
trait RoutesQueue
{
    protected function routeTo(string $queue): static
    {
        $this->onQueue($queue);
        $this->onConnection(QueueTopology::connectionFor($queue));

        return $this;
    }
}
