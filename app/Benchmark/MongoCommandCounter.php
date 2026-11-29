<?php

namespace App\Benchmark;

use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;

/**
 * Counts the commands the MongoDB driver sends to one database (APM CommandStartedEvent):
 * find, insert, update, delete, findAndModify, aggregate, count, getMore...
 * Server monitoring (hello, heartbeats) is not a command event and is not counted.
 */
final class MongoCommandCounter implements CommandSubscriber
{
    private static ?self $instance = null;

    /** @var array<string, array<string, int>> database => command => count */
    private array $counts = [];

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self;
            \MongoDB\Driver\Monitoring\addSubscriber(self::$instance);
        }

        return self::$instance;
    }

    public function reset(string $database): void
    {
        $this->counts[$database] = [];
    }

    /**
     * @return array{total: int, by_command: array<string, int>}
     */
    public function take(string $database): array
    {
        $byCommand = $this->counts[$database] ?? [];
        $this->counts[$database] = [];
        ksort($byCommand);

        return ['total' => array_sum($byCommand), 'by_command' => $byCommand];
    }

    public function commandStarted(CommandStartedEvent $event): void
    {
        $database = $event->getDatabaseName();
        if (array_key_exists($database, $this->counts)) {
            $name = $event->getCommandName();
            $this->counts[$database][$name] = ($this->counts[$database][$name] ?? 0) + 1;
        }
    }

    public function commandSucceeded(CommandSucceededEvent $event): void {}

    public function commandFailed(CommandFailedEvent $event): void {}
}
