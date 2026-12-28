<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Executor\Promise\Promise;

/**
 * Deferred fields of one object that are executed together, for one or more delivery groups.
 */
class ExecutionGroup
{
    /** @var list<DeliveryGroup> */
    public array $deliveryGroups;

    /** @var list<string|int> */
    public array $path;

    /** @var (\Closure(): (ExecutionGroupResult|Promise))|null Null once it is started, to release its memory */
    public ?\Closure $execute;

    /** Null again once it is delivered, to release its memory. */
    public ?ExecutionGroupResult $result = null;

    public ?\Throwable $error = null;

    /**
     * @param list<DeliveryGroup> $deliveryGroups
     * @param list<string|int> $path
     * @param \Closure(): (ExecutionGroupResult|Promise) $execute
     */
    public function __construct(array $deliveryGroups, array $path, \Closure $execute)
    {
        $this->deliveryGroups = $deliveryGroups;
        $this->path = $path;
        $this->execute = $execute;
    }

    public function isNeeded(): bool
    {
        foreach ($this->deliveryGroups as $group) {
            if ($group->isActive) {
                return true;
            }
        }

        return false;
    }
}
