<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Error\Error;

/**
 * Collects the entries of the next payload.
 */
class IncrementalPublisher
{
    protected int $nextId = 0;

    /** @var list<array<string, mixed>> */
    protected array $pending = [];

    /** @var list<array<string, mixed>> */
    protected array $incremental = [];

    /** @var list<array<string, mixed>> */
    protected array $completed = [];

    /** @param list<DeliveryGroup> $groups */
    public function announce(array $groups): void
    {
        foreach ($groups as $group) {
            $group->id = (string) $this->nextId++;

            $entry = ['id' => $group->id, 'path' => $group->path];
            if ($group->label !== null) {
                $entry['label'] = $group->label;
            }

            $this->pending[] = $entry;
        }
    }

    public function deliver(DeliveryGroup $group, ExecutionGroup $executionGroup): void
    {
        $result = $executionGroup->result;
        assert($result !== null, 'Only successful execution groups are delivered.');

        // The group with the longest path leaves the shortest path to repeat in the entry.
        $closest = $group;
        foreach ($executionGroup->deliveryGroups as $candidate) {
            if ($candidate->id !== null && count($candidate->path) > count($closest->path)) {
                $closest = $candidate;
            }
        }

        $entry = ['id' => $closest->id, 'data' => $result->data];
        if ($result->errors !== []) {
            $entry['errors'] = $result->errors;
        }

        $subPath = array_slice($executionGroup->path, count($closest->path));
        if ($subPath !== []) {
            $entry['subPath'] = $subPath;
        }

        $this->incremental[] = $entry;
    }

    public function complete(DeliveryGroup $group, ?Error $error = null): void
    {
        $entry = ['id' => $group->id];
        if ($error !== null) {
            $entry['errors'] = [$error];
        }

        $this->completed[] = $entry;
        $group->id = null;
    }

    /** @return array<string, list<array<string, mixed>>> Empty if nothing changed for the client */
    public function flush(): array
    {
        $payload = array_filter([
            'pending' => $this->pending,
            'incremental' => $this->incremental,
            'completed' => $this->completed,
        ]);

        $this->pending = [];
        $this->incremental = [];
        $this->completed = [];

        return $payload;
    }
}
