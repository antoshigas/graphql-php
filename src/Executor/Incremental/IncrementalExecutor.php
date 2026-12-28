<?php declare(strict_types=1);

namespace GraphQL\Executor\Incremental;

use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Executor\ExecutionContext;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\ReferenceExecutor;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;

/**
 * Supports `@defer` on fragments.
 *
 * The promise is fulfilled with ExperimentalIncrementalExecutionResults if a part of the operation is deferred, otherwise with an ExecutionResult.
 *
 * @see https://github.com/graphql/graphql-js/blob/v17.1.0/src/execution/incremental/IncrementalExecutor.ts
 */
class IncrementalExecutor extends ReferenceExecutor
{
    /** Whether tasks of another execution were queued first, as happens when a resolver executes an operation. */
    protected bool $isNested;

    /** @var array<int, DeferUsage> The fragments that wait for the fields this instance executes, keyed by object id */
    protected array $owners = [];

    /** @var \SplObjectStorage<DeferrableFields, ExecutionPlan> */
    protected \SplObjectStorage $executionPlans;

    /** @var list<DeliveryGroup> */
    protected array $deliveryGroups = [];

    /** @var list<ExecutionGroup> */
    protected array $executionGroups = [];

    /** @var array<string, true> Paths of fields and list items that became null because of an error */
    protected array $nulledPaths = [];

    /** @throws InvariantViolation */
    protected function __construct(ExecutionContext $context)
    {
        if (! $context->promiseAdapter instanceof SyncPromiseAdapter) {
            throw new InvariantViolation('Incremental delivery requires the SyncPromiseAdapter.');
        }

        parent::__construct($context);
        $this->isNested = ! SyncPromiseQueue::isEmpty();
        $this->executionPlans = new \SplObjectStorage();
    }

    /**
     * Creates an executor for deferred fields, which collects its own errors and deferred work.
     *
     * @param array<int, DeferUsage> $owners
     */
    protected function forOwners(array $owners): self
    {
        $executor = clone $this;
        $executor->exeContext = clone $this->exeContext;
        $executor->exeContext->errors = [];
        $executor->owners = $owners;
        $executor->executionPlans = new \SplObjectStorage();
        $executor->deliveryGroups = [];
        $executor->executionGroups = [];
        $executor->nulledPaths = [];

        return $executor;
    }

    /** @return ExecutionResult|ExperimentalIncrementalExecutionResults|Promise */
    protected function buildResponse($data)
    {
        $result = parent::buildResponse($data);
        if (! $result instanceof ExecutionResult || $result->data === null) {
            return $result;
        }

        $work = $this->incrementalWork();
        if ($work->executionGroups === []) {
            return $result;
        }

        $promiseAdapter = $this->exeContext->promiseAdapter;
        assert($promiseAdapter instanceof SyncPromiseAdapter, 'Checked in constructor.');

        $publisher = new IncrementalPublisher();
        $workQueue = new WorkQueue($promiseAdapter, $publisher, $work);

        $initialResult = ['data' => static::fixResultsIfEmptyArray($result->data)];
        if ($result->errors !== []) {
            $initialResult['errors'] = $result->errors;
        }

        return new ExperimentalIncrementalExecutionResults(
            $initialResult + $publisher->flush() + ['hasNext' => true],
            $workQueue->payloads(! $this->isNested)
        );
    }

    /** Leaves out work below positions that became null, since its data could not be merged into the response. */
    protected function incrementalWork(): IncrementalWork
    {
        $executionGroups = array_values(array_filter(
            $this->executionGroups,
            fn (ExecutionGroup $executionGroup): bool => ! $this->isNulled($executionGroup->path)
        ));

        $work = new IncrementalWork($this->deliveryGroups, $executionGroups);

        // The execution groups keep this executor alive, so it must not hold on to all of them.
        $this->deliveryGroups = [];
        $this->executionGroups = [];

        return $work;
    }

    /** @param list<string|int> $path */
    protected function isNulled(array $path): bool
    {
        if ($this->nulledPaths === []) {
            return false;
        }

        while ($path !== []) {
            if (isset($this->nulledPaths[static::pathKey($path)])) {
                return true;
            }

            array_pop($path);
        }

        return false;
    }

    /** @param list<string|int> $path */
    protected static function pathKey(array $path): string
    {
        return implode('.', $path);
    }

    protected function handleFieldError($rawError, \ArrayObject $fieldNodes, array $path, array $unaliasedPath, Type $returnType): void
    {
        if (! $returnType instanceof NonNull && $this->isNulled($path)) {
            return;
        }

        parent::handleFieldError($rawError, $fieldNodes, $path, $unaliasedPath, $returnType);

        $this->nulledPaths[static::pathKey($path)] = true;
    }

    protected function completeValue(
        Type $returnType,
        \ArrayObject $fieldNodes,
        ResolveInfo $info,
        array $path,
        array $unaliasedPath,
        $result,
        $contextValue
    ) {
        // A promise may settle after its position became null, then nobody needs its fields.
        if ($this->isNulled($path)) {
            return null;
        }

        return parent::completeValue($returnType, $fieldNodes, $info, $path, $unaliasedPath, $result, $contextValue);
    }

    /** Collects into its own object, since the given ones cannot hold the `@defer` directives. */
    protected function collectFields(
        ObjectType $runtimeType,
        SelectionSetNode $selectionSet,
        \ArrayObject $fields,
        \ArrayObject $visitedFragmentNames
    ): \ArrayObject {
        $deferrableFields = new DeferrableFields();
        $this->collectDeferrableFields($runtimeType, $selectionSet, $deferrableFields, null);

        return $deferrableFields;
    }

    protected function collectSubFields(ObjectType $returnType, \ArrayObject $fieldNodes): \ArrayObject
    {
        assert($fieldNodes instanceof DeferrableFieldNodes, 'All fields are collected by this class.');

        // @phpstan-ignore-next-line generics of SplObjectStorage are not inferred from empty instantiation
        $returnTypeCache = $this->subFieldCache[$returnType] ??= new \SplObjectStorage();

        if (! isset($returnTypeCache[$fieldNodes])) {
            $subFields = new DeferrableFields();
            foreach ($fieldNodes as $i => $fieldNode) {
                if (isset($fieldNode->selectionSet)) {
                    $this->collectDeferrableFields($returnType, $fieldNode->selectionSet, $subFields, $fieldNodes->deferUsages[$i]);
                }
            }

            $returnTypeCache[$fieldNodes] = $subFields;
        }

        return $returnTypeCache[$fieldNodes];
    }

    /**
     * @throws \Exception
     * @throws Error
     */
    protected function collectDeferrableFields(
        ObjectType $runtimeType,
        SelectionSetNode $selectionSet,
        DeferrableFields $fields,
        ?DeferUsage $deferUsage
    ): void {
        foreach ($selectionSet->selections as $selection) {
            assert($selection instanceof FieldNode || $selection instanceof InlineFragmentNode || $selection instanceof FragmentSpreadNode, 'There are no other selections.');

            if (! $this->shouldIncludeNode($selection)) {
                continue;
            }

            if ($selection instanceof FieldNode) {
                $fields->add(static::getFieldEntryKey($selection), $selection, $deferUsage);
                continue;
            }

            $fragment = $selection instanceof FragmentSpreadNode
                ? $this->exeContext->fragments[$selection->name->value] ?? null
                : $selection;
            if ($fragment === null || ! $this->doesFragmentConditionMatch($fragment, $runtimeType)) {
                continue;
            }

            $newDeferUsage = $this->getDeferUsage($selection, $deferUsage);
            $fragmentDeferUsage = $newDeferUsage ?? $deferUsage;

            if ($selection instanceof FragmentSpreadNode && ! $fields->visitFragment($selection->name->value, $fragmentDeferUsage)) {
                continue;
            }

            if ($newDeferUsage !== null) {
                $fields->newDeferUsages[] = $newDeferUsage;
            }

            $this->collectDeferrableFields($runtimeType, $fragment->selectionSet, $fields, $fragmentDeferUsage);
        }
    }

    /**
     * @param InlineFragmentNode|FragmentSpreadNode $fragment
     *
     * @throws \Exception
     * @throws Error
     */
    protected function getDeferUsage(Node $fragment, ?DeferUsage $parent): ?DeferUsage
    {
        foreach ($fragment->directives as $directive) {
            if ($directive->name->value !== Directive::DEFER_NAME) {
                continue;
            }

            $arguments = Values::getArgumentValues(
                Directive::deferDirective(),
                $directive,
                $this->exeContext->variableValues,
                $this->exeContext->schema
            );
            if (($arguments[Directive::IF_ARGUMENT_NAME] ?? true) === false) {
                return null;
            }

            if ($this->exeContext->operation->operation === 'subscription') {
                throw new Error('The `@defer` directive is not supported on subscription operations. Disable it by setting the `if` argument to `false`.', $directive);
            }

            $label = $arguments[Directive::LABEL_ARGUMENT_NAME] ?? null;

            return new DeferUsage($directive, is_string($label) ? $label : null, $parent);
        }

        return null;
    }

    protected function executeFields(ObjectType $parentType, $rootValue, array $path, array $unaliasedPath, \ArrayObject $fields, $contextValue)
    {
        return $this->executeWithPlan(
            $parentType,
            $rootValue,
            $path,
            $unaliasedPath,
            $fields,
            $contextValue,
            fn (DeferrableFields $fields) => parent::executeFields($parentType, $rootValue, $path, $unaliasedPath, $fields, $contextValue)
        );
    }

    protected function executeFieldsSerially(ObjectType $parentType, $rootValue, array $path, array $unaliasedPath, \ArrayObject $fields, $contextValue)
    {
        return $this->executeWithPlan(
            $parentType,
            $rootValue,
            $path,
            $unaliasedPath,
            $fields,
            $contextValue,
            fn (DeferrableFields $fields) => parent::executeFieldsSerially($parentType, $rootValue, $path, $unaliasedPath, $fields, $contextValue)
        );
    }

    /**
     * Executes the fields that are not deferred, and remembers the others.
     *
     * @param mixed $rootValue
     * @param list<string|int> $path
     * @param list<string|int> $unaliasedPath
     * @param \ArrayObject<string, \ArrayObject<int, FieldNode>> $fields
     * @param mixed $contextValue
     * @param \Closure(DeferrableFields): mixed $execute
     *
     * @return mixed
     */
    protected function executeWithPlan(
        ObjectType $parentType,
        $rootValue,
        array $path,
        array $unaliasedPath,
        \ArrayObject $fields,
        $contextValue,
        \Closure $execute
    ) {
        assert($fields instanceof DeferrableFields, 'All fields are collected by this class.');

        if ($this->owners === [] && ! $fields->hasDeferredNodes && $fields->newDeferUsages === []) {
            return $execute($fields);
        }

        $plan = $this->executionPlans[$fields] ??= new ExecutionPlan($fields, $this->owners);
        $newDeliveryGroups = $this->createDeliveryGroups($fields->newDeferUsages, $path);

        $data = $execute($plan->fields);

        array_push($this->deliveryGroups, ...$newDeliveryGroups);
        foreach ($plan->deferred as ['owners' => $owners, 'fields' => $deferredFields]) {
            $this->executionGroups[] = new ExecutionGroup(
                $this->findDeliveryGroups($owners, $path),
                $path,
                fn () => $this->forOwners($owners)->executeDeferredFields($parentType, $rootValue, $path, $unaliasedPath, $deferredFields, $contextValue)
            );
        }

        return $data;
    }

    /**
     * @param mixed $rootValue
     * @param list<string|int> $path
     * @param list<string|int> $unaliasedPath
     * @param mixed $contextValue
     *
     * @throws Error
     * @throws InvariantViolation
     *
     * @return ExecutionGroupResult|Promise
     */
    protected function executeDeferredFields(ObjectType $parentType, $rootValue, array $path, array $unaliasedPath, DeferrableFields $fields, $contextValue)
    {
        $data = parent::executeFields($parentType, $rootValue, $path, $unaliasedPath, $fields, $contextValue);
        $buildResult = fn ($data): ExecutionGroupResult => new ExecutionGroupResult($data, $this->exeContext->errors, $this->incrementalWork());

        $promise = $this->getPromise($data);

        return $promise === null
            ? $buildResult($data)
            : $promise->then($buildResult);
    }

    /**
     * @param list<DeferUsage> $deferUsages Parents come before their children
     * @param list<string|int> $path
     *
     * @return list<DeliveryGroup>
     */
    protected function createDeliveryGroups(array $deferUsages, array $path): array
    {
        $groups = [];
        foreach ($deferUsages as $deferUsage) {
            $parent = $deferUsage->parent === null
                ? null
                : $this->findDeliveryGroup($deferUsage->parent, $path);

            $groups[] = $deferUsage->deliveryGroups[static::pathKey($path)] = new DeliveryGroup($path, $deferUsage->label, $parent);
        }

        return $groups;
    }

    /**
     * @param array<int, DeferUsage> $deferUsages
     * @param list<string|int> $path
     *
     * @return list<DeliveryGroup>
     */
    protected function findDeliveryGroups(array $deferUsages, array $path): array
    {
        $groups = [];
        foreach ($deferUsages as $deferUsage) {
            $groups[] = $this->findDeliveryGroup($deferUsage, $path);
        }

        return $groups;
    }

    /**
     * Finds the group of a fragment that contains the given path.
     *
     * @param list<string|int> $path
     */
    protected function findDeliveryGroup(DeferUsage $deferUsage, array $path): DeliveryGroup
    {
        while (! isset($deferUsage->deliveryGroups[static::pathKey($path)])) {
            assert($path !== [], 'Groups are created before the fields in them are executed.');
            array_pop($path);
        }

        return $deferUsage->deliveryGroups[static::pathKey($path)];
    }
}
