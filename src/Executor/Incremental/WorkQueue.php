<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Error\Error;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\Executor\Promise\Promise;

/**
 * Executes deferred work, and publishes the fragments as soon as they are complete.
 *
 * Results that are available immediately are published one by one.
 * Work that waits for a promise is started together first, so that `Deferred` can still batch across fragments.
 *
 * @see https://github.com/graphql/graphql-js/blob/v17.1.0/src/execution/incremental/WorkQueue.ts
 */
class WorkQueue
{
    protected SyncPromiseAdapter $promiseAdapter;

    protected IncrementalPublisher $publisher;

    /** @var array<int, DeliveryGroup> Announced groups that are not completed, keyed by object id */
    protected array $released = [];

    /** @var \SplQueue<ExecutionGroup> */
    protected \SplQueue $toStart;

    /** @var \SplQueue<ExecutionGroup> */
    protected \SplQueue $settled;

    /** @var (callable(null): mixed)|null */
    protected $notifySettled;

    public function __construct(SyncPromiseAdapter $promiseAdapter, IncrementalPublisher $publisher, IncrementalWork $initialWork)
    {
        $this->promiseAdapter = $promiseAdapter;
        $this->publisher = $publisher;
        $this->toStart = new \SplQueue();
        $this->settled = new \SplQueue();

        $rootGroups = $this->withoutEmptyGroups($this->integrate($initialWork));
        $this->publisher->announce($rootGroups);
        $this->release($rootGroups);
    }

    /**
     * @param bool $finishTasks Whether to run the tasks that are left at the end, false if they may belong to another execution
     *
     * @throws \Throwable
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function payloads(bool $finishTasks): \Generator
    {
        // Everything that is queued from now on belongs to this execution.
        $finishTasks = $finishTasks || SyncPromiseQueue::isEmpty();

        try {
            while ($this->released !== []) {
                $this->process($this->nextSettled());

                $payload = $this->publisher->flush();
                if ($payload !== []) {
                    yield $payload + ['hasNext' => $this->released !== []];
                }
            }
        } finally {
            // Failed fragments, or a client that stopped reading, leave tasks that must not run during the next execution.
            if ($finishTasks) {
                SyncPromiseQueue::run();
            }
        }
    }

    /**
     * Adds newly discovered work, and returns the groups that are not nested in another one.
     *
     * @return list<DeliveryGroup>
     */
    protected function integrate(IncrementalWork $work): array
    {
        $discovered = [];
        foreach ($work->deliveryGroups as $group) {
            $discovered[spl_object_id($group)] = $group;
        }

        $rootGroups = [];
        foreach ($work->deliveryGroups as $group) {
            $this->addGroup($group, $discovered, $rootGroups);
        }

        foreach ($work->executionGroups as $executionGroup) {
            foreach ($executionGroup->deliveryGroups as $group) {
                if (! $group->isActive) {
                    continue;
                }

                $group->executionGroups[spl_object_id($executionGroup)] = $executionGroup;
                ++$group->unfinished;

                if (isset($this->released[spl_object_id($group)])) {
                    $this->toStart->enqueue($executionGroup);
                }
            }
        }

        return $rootGroups;
    }

    /**
     * Nested fragments are discovered before the fragments around them, so parents are added first.
     *
     * @param array<int, DeliveryGroup> $discovered Groups that are not added yet, keyed by object id
     * @param list<DeliveryGroup> $rootGroups
     */
    protected function addGroup(DeliveryGroup $group, array &$discovered, array &$rootGroups): void
    {
        $id = spl_object_id($group);
        if (! isset($discovered[$id])) {
            return;
        }

        unset($discovered[$id]);

        $parent = $group->parent;
        if ($parent === null) {
            $rootGroups[] = $group;
        } else {
            $this->addGroup($parent, $discovered, $rootGroups);

            // The parent failed, so the client will never hear about its children.
            if (! $parent->isActive) {
                return;
            }

            $parent->children[] = $group;
        }

        $group->isActive = true;
    }

    /**
     * Replaces groups that have nothing to deliver with their children.
     *
     * @param list<DeliveryGroup> $groups
     *
     * @return list<DeliveryGroup>
     */
    protected function withoutEmptyGroups(array $groups): array
    {
        $nonEmpty = [];
        foreach ($groups as $group) {
            if (! $group->isActive) {
                continue;
            }

            if ($group->executionGroups !== []) {
                $nonEmpty[] = $group;
                continue;
            }

            $group->isActive = false;
            array_push($nonEmpty, ...$this->withoutEmptyGroups($group->children));
        }

        return $nonEmpty;
    }

    /** @param list<DeliveryGroup> $groups */
    protected function release(array $groups): void
    {
        foreach ($groups as $group) {
            $this->released[spl_object_id($group)] = $group;
            foreach ($group->executionGroups as $executionGroup) {
                $this->toStart->enqueue($executionGroup);
            }
        }
    }

    /** @throws \Throwable */
    protected function nextSettled(): ExecutionGroup
    {
        while ($this->settled->isEmpty()) {
            if (! $this->toStart->isEmpty()) {
                $this->start($this->toStart->dequeue());
            } else {
                $this->promiseAdapter->waitStepwise($this->promiseAdapter->create(function (callable $resolve): void {
                    $this->notifySettled = $resolve;
                }));
            }
        }

        return $this->settled->dequeue();
    }

    protected function start(ExecutionGroup $executionGroup): void
    {
        $execute = $executionGroup->execute;

        // Work that several fragments share is enqueued for each of them, but only a failure has to be reported again.
        if ($execute === null && $executionGroup->error === null) {
            return;
        }

        if (! $executionGroup->isNeeded()) {
            return;
        }

        if ($execute === null) {
            $this->settled->enqueue($executionGroup);

            return;
        }

        $executionGroup->execute = null;

        try {
            $result = $execute();
        } catch (\Throwable $error) {
            $this->settle($executionGroup, null, $error);

            return;
        }

        if ($result instanceof Promise) {
            $result->then(
                function (ExecutionGroupResult $result) use ($executionGroup): void {
                    $this->settle($executionGroup, $result);
                },
                function (\Throwable $error) use ($executionGroup): void {
                    $this->settle($executionGroup, null, $error);
                }
            );

            return;
        }

        $this->settle($executionGroup, $result);
    }

    protected function settle(ExecutionGroup $executionGroup, ?ExecutionGroupResult $result, ?\Throwable $error = null): void
    {
        $executionGroup->result = $result;
        $executionGroup->error = $error;
        $this->settled->enqueue($executionGroup);

        if ($this->notifySettled !== null) {
            $notifySettled = $this->notifySettled;
            $this->notifySettled = null;
            $notifySettled(null);
        }
    }

    /** @throws \Throwable */
    protected function process(ExecutionGroup $executionGroup): void
    {
        $error = $executionGroup->error;
        if ($error instanceof Error) {
            $this->fail($executionGroup, $error);

            return;
        }

        if ($error !== null) {
            throw $error;
        }

        $this->succeed($executionGroup);
    }

    protected function succeed(ExecutionGroup $executionGroup): void
    {
        if (! $executionGroup->isNeeded()) {
            return;
        }

        assert($executionGroup->result !== null, 'Successful execution groups have a result.');
        $this->integrate($executionGroup->result->work);

        $newGroups = [];
        foreach ($executionGroup->deliveryGroups as $group) {
            if ($group->isActive) {
                --$group->unfinished;
                array_push($newGroups, ...$this->completeIfFinished($group));
            }
        }

        // A child may have been finished already, because it shares its fields with another fragment.
        for ($i = 0; isset($newGroups[$i]); ++$i) {
            $group = $newGroups[$i];
            $this->release([$group]);
            array_push($newGroups, ...$this->completeIfFinished($group));
        }
    }

    /** @return list<DeliveryGroup> The children to release */
    protected function completeIfFinished(DeliveryGroup $group): array
    {
        if ($group->unfinished > 0 || ! isset($this->released[spl_object_id($group)])) {
            return [];
        }

        foreach ($group->executionGroups as $id => $executionGroup) {
            $this->publisher->deliver($group, $executionGroup);

            foreach ($executionGroup->deliveryGroups as $owner) {
                unset($owner->executionGroups[$id]);
            }

            $executionGroup->result = null;
        }

        $this->publisher->complete($group);
        $this->deactivate($group);

        $children = $this->withoutEmptyGroups($group->children);
        $this->publisher->announce($children);

        return $children;
    }

    protected function fail(ExecutionGroup $executionGroup, Error $error): void
    {
        foreach ($executionGroup->deliveryGroups as $group) {
            if (isset($this->released[spl_object_id($group)])) {
                $this->publisher->complete($group, $error);
                $this->discard($group);
            }
        }
    }

    protected function discard(DeliveryGroup $group): void
    {
        $this->deactivate($group);
        foreach ($group->children as $child) {
            $this->discard($child);
        }

        // Nobody else may need the results, so release their memory.
        $group->children = [];
        $group->executionGroups = [];
    }

    protected function deactivate(DeliveryGroup $group): void
    {
        $group->isActive = false;
        unset($this->released[spl_object_id($group)]);
    }
}
