<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

/**
 * Deferred work that was discovered while a part of the response was executed.
 */
class IncrementalWork
{
    /** @var list<DeliveryGroup> */
    public array $deliveryGroups;

    /** @var list<ExecutionGroup> */
    public array $executionGroups;

    /**
     * @param list<DeliveryGroup> $deliveryGroups
     * @param list<ExecutionGroup> $executionGroups
     */
    public function __construct(array $deliveryGroups, array $executionGroups)
    {
        $this->deliveryGroups = $deliveryGroups;
        $this->executionGroups = $executionGroups;
    }
}
