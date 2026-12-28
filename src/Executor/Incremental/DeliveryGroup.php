<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

/**
 * A deferred fragment at one position of the response, which the client sees as one `pending` entry.
 */
class DeliveryGroup
{
    /** @var list<string|int> */
    public array $path;

    public ?string $label;

    public ?DeliveryGroup $parent;

    /** Only set between the announcement and the completion of the group. */
    public ?string $id = null;

    /** False before the group is discovered, and after it is completed or discarded. */
    public bool $isActive = false;

    /** @var list<DeliveryGroup> */
    public array $children = [];

    /** @var array<int, ExecutionGroup> Work that is not delivered yet, keyed by object id */
    public array $executionGroups = [];

    /** Number of execution groups that did not succeed yet. */
    public int $unfinished = 0;

    /** @param list<string|int> $path */
    public function __construct(array $path, ?string $label, ?DeliveryGroup $parent)
    {
        $this->path = $path;
        $this->label = $label;
        $this->parent = $parent;
    }
}
