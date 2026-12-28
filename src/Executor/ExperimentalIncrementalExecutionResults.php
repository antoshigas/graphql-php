<?php declare(strict_types=1);

namespace GraphQL\Executor;

/**
 * The result of an operation that uses `@defer` or `@stream`.
 *
 * The payloads follow the incremental delivery format of graphql-js v17.
 * Their `errors` may contain instances of `GraphQL\Error\Error`, which the server formats like any other error.
 * The last payload should contain `'hasNext' => false`.
 *
 * @see https://github.com/graphql/graphql-js/blob/v17.1.0/src/execution/incremental/IncrementalExecutor.ts
 *
 * @phpstan-type IncrementalPayload array<string, mixed>
 */
class ExperimentalIncrementalExecutionResults
{
    /**
     * @var array<string, mixed>
     *
     * @phpstan-var IncrementalPayload
     */
    public array $initialResult;

    /**
     * Executes the remaining work while it is iterated.
     *
     * @var iterable<array<string, mixed>>
     *
     * @phpstan-var iterable<IncrementalPayload>
     */
    public iterable $subsequentResults;

    /**
     * @param array<string, mixed> $initialResult
     * @param iterable<array<string, mixed>> $subsequentResults
     *
     * @phpstan-param IncrementalPayload $initialResult
     * @phpstan-param iterable<IncrementalPayload> $subsequentResults
     */
    public function __construct(array $initialResult, iterable $subsequentResults)
    {
        $this->initialResult = $initialResult;
        $this->subsequentResults = $subsequentResults;
    }
}
