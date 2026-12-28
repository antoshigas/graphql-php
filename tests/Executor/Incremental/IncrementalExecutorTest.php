<?php declare(strict_types=1);

namespace GraphQL\Tests\Executor\Incremental;

use GraphQL\Deferred;
use GraphQL\Error\UserError;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use GraphQL\Executor\Incremental\IncrementalExecutor;
use GraphQL\Executor\Promise\Adapter\SyncPromise;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Language\Parser;
use GraphQL\Utils\BuildSchema;
use PHPUnit\Framework\TestCase;

/**
 * Covers the integration with promises, see DeferTest for the results.
 */
final class IncrementalExecutorTest extends TestCase
{
    /** @throws \Exception */
    public function testWaitsForAdaptersThatResolvePromisesWhileWaiting(): void
    {
        $adapter = new class extends SyncPromiseAdapter {
            /** @var array<string, callable(string): mixed> */
            public array $requested = [];

            /** @var list<string> */
            public array $loads = [];

            /** @throws \Exception */
            public function load(string $key): Promise
            {
                return $this->create(function (callable $resolve) use ($key): void {
                    $this->requested[$key] = $resolve;
                });
            }

            protected function onWait(Promise $promise): void
            {
                if ($this->requested === []) {
                    return;
                }

                $this->loads[] = implode(',', array_keys($this->requested));
                foreach ($this->requested as $key => $resolve) {
                    $resolve("loaded {$key}");
                }

                $this->requested = [];
            }
        };

        $results = $this->execute('{ ... @defer { a } ... @defer { b } }', [
            'a' => static fn (): Promise => $adapter->load('a'),
            'b' => static fn (): Promise => $adapter->load('b'),
        ], $adapter);

        self::assertSame([['a' => 'loaded a'], ['b' => 'loaded b']], $this->incrementalData($results));
        self::assertSame(['a,b'], $adapter->loads);
    }

    /** @throws \Exception */
    public function testPreparesTheAdapterAfterDeferredFieldsWereResolved(): void
    {
        $adapter = new class extends SyncPromiseAdapter {
            public bool $isLoaded = false;

            protected function beforeWait(Promise $promise): void
            {
                $this->isLoaded = true;
            }
        };

        $results = $this->execute('{ ... @defer { a } }', [
            'a' => static function () use ($adapter): Deferred {
                $adapter->isLoaded = false;

                return new Deferred(static fn (): string => $adapter->isLoaded ? 'loaded' : 'missing');
            },
        ], $adapter);

        self::assertSame([['a' => 'loaded']], $this->incrementalData($results));
    }

    /** @throws \Exception */
    public function testLoadsDataOfSiblingFragmentsAndListItemsTogether(): void
    {
        $buffer = [];
        /** @var \ArrayObject<int, string> $batches */
        $batches = new \ArrayObject();
        $load = static function (string $key) use (&$buffer, $batches): Deferred {
            $buffer[] = $key;

            return new Deferred(static function () use ($key, &$buffer, $batches): string {
                if ($buffer !== []) {
                    $batches[] = implode(',', $buffer);
                    $buffer = [];
                }

                return $key;
            });
        };

        $results = $this->execute('{ list { ... @defer { a } } ... @defer { b } }', [
            'list' => [
                ['a' => static fn (): Deferred => $load('first')],
                ['a' => static fn (): Deferred => $load('second')],
            ],
            'b' => static fn (): Deferred => $load('sibling'),
        ]);

        self::assertCount(3, $this->incrementalData($results));
        self::assertCount(1, $batches);
    }

    /** @throws \Exception */
    public function testLeavesNoTasksInTheQueueWhenTheClientStopsReading(): void
    {
        $results = $this->execute('{ ... @defer { a } ... @defer { b } }', [
            'a' => static fn (): Deferred => new Deferred(static fn (): string => 'slow'),
            'b' => 'fast',
        ]);

        foreach ($results->subsequentResults as $payload) {
            self::assertSame([['id' => '1', 'data' => ['b' => 'fast']]], $payload['incremental']);
            break;
        }

        self::assertFalse(SyncPromiseQueue::isEmpty());
        unset($results);
        self::assertTrue(SyncPromiseQueue::isEmpty());
    }

    /** @throws \Exception */
    public function testLeavesNoTasksInTheQueueWhenAFragmentFails(): void
    {
        $results = $this->execute('{ ... @defer { a nonNull } }', [
            'a' => static fn (): Deferred => new Deferred(static fn (): string => 'slow'),
            'nonNull' => null,
        ]);

        self::assertSame([], $this->incrementalData($results));
        self::assertTrue(SyncPromiseQueue::isEmpty());
    }

    /** @throws \Exception */
    public function testDoesNotStartWorkThatOnlyFailedFragmentsNeed(): void
    {
        $calls = 0;
        $results = $this->execute('{ object { a } ... @defer { object { nonNull } b } ... @defer { a } }', [
            'object' => ['a' => 'A', 'nonNull' => null],
            'b' => static function () use (&$calls): string {
                ++$calls;

                return 'unwanted';
            },
            'a' => 'A',
        ]);

        self::assertSame([['a' => 'A']], $this->incrementalData($results));
        self::assertSame(0, $calls);
    }

    /** @throws \Exception */
    public function testOmitsErrorsBelowAPositionThatIsAlreadyNull(): void
    {
        $late = new SyncPromise();
        $keep = new SyncPromise();
        $results = $this->execute('{ ... @defer { object { nonNull a } b } }', [
            'object' => ['nonNull' => null, 'a' => static fn (): SyncPromise => $late],
            'b' => static function () use ($late, $keep): SyncPromise {
                $late->reject(new UserError('late'));
                $keep->resolve('B');

                return $keep;
            },
        ]);

        foreach ($results->subsequentResults as $payload) {
            self::assertSame(['object' => null, 'b' => 'B'], $payload['incremental'][0]['data']);
            self::assertCount(1, $payload['incremental'][0]['errors']);
            self::assertSame(['object', 'nonNull'], $payload['incremental'][0]['errors'][0]->getPath());
        }
    }

    /** @throws \Exception */
    public function testRejectsNullAsCondition(): void
    {
        $adapter = new SyncPromiseAdapter();
        $result = $adapter->wait($this->promise($adapter, '{ ... @defer(if: null) { a } }', ['a' => 'A']));

        self::assertInstanceOf(ExecutionResult::class, $result);
        self::assertNull($result->data);
        self::assertCount(1, $result->errors);
    }

    /** @throws \Exception */
    public function testReleasesDeliveredData(): void
    {
        $results = $this->execute('{ list { ... @defer { a } } }', [
            'list' => array_fill(0, 200, ['a' => static fn (): string => str_repeat('a', 50000)]),
        ]);

        $memoryUsages = [];
        foreach ($results->subsequentResults as $payload) {
            unset($payload);
            $memoryUsages[] = memory_get_usage();
        }

        self::assertCount(200, $memoryUsages);
        self::assertLessThan(1000000, $memoryUsages[199] - $memoryUsages[10]);
    }

    /** @throws \Exception */
    public function testReleasesDataOfFailedFragments(): void
    {
        $results = $this->execute('{ list { object { nonNull } ... @defer { object { a } nonNull } } }', [
            'list' => array_fill(0, 200, [
                'object' => ['a' => static fn (): string => str_repeat('a', 50000), 'nonNull' => 'B'],
                'nonNull' => null,
            ]),
        ]);

        $memoryUsages = [];
        foreach ($results->subsequentResults as $payload) {
            unset($payload);
            gc_collect_cycles();
            $memoryUsages[] = memory_get_usage();
        }

        self::assertCount(200, $memoryUsages);
        self::assertLessThan(1000000, $memoryUsages[198] - $memoryUsages[10]);
    }

    /** @throws \Exception */
    public function testLeavesTheQueueEmptyWhenATaskWasQueuedBeforeTheExecution(): void
    {
        $queuedBefore = new Deferred(static fn (): string => 'B');
        $results = $this->execute('{ b object { nonNull } ... @defer { object { a } nonNull } }', [
            'object' => ['a' => static fn (): Deferred => new Deferred(static fn (): string => 'slow'), 'nonNull' => 'C'],
            'b' => $queuedBefore,
            'nonNull' => null,
        ]);

        self::assertSame([], $this->incrementalData($results));
        self::assertTrue(SyncPromiseQueue::isEmpty());
    }

    /** @throws \Exception */
    public function testDoesNotRunTasksOfTheExecutionAroundIt(): void
    {
        $order = [];
        $results = $this->execute('{ ... @defer { a } ... @defer { b } }', [
            'a' => static function () use (&$order): Deferred {
                return new Deferred(static function () use (&$order): string {
                    $order[] = 'outer task';

                    return 'A';
                });
            },
            'b' => function () use (&$order): string {
                self::assertSame([['a' => 'inner']], $this->incrementalData($this->execute('{ ... @defer { a } }', ['a' => 'inner'])));
                $order[] = 'inner execution finished';

                return 'B';
            },
        ]);

        self::assertSame([['b' => 'B'], ['a' => 'A']], $this->incrementalData($results));
        self::assertSame(['inner execution finished', 'outer task'], $order);
    }

    /**
     * @param array<string, mixed> $rootValue
     *
     * @throws \Exception
     */
    private function execute(string $query, array $rootValue, ?SyncPromiseAdapter $adapter = null): ExperimentalIncrementalExecutionResults
    {
        $adapter ??= new SyncPromiseAdapter();
        $results = $adapter->wait($this->promise($adapter, $query, $rootValue));
        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);

        return $results;
    }

    /**
     * @param array<string, mixed> $rootValue
     *
     * @throws \Exception
     */
    private function promise(SyncPromiseAdapter $adapter, string $query, array $rootValue): Promise
    {
        $schema = BuildSchema::build('
          type Query {
            a: String
            b: String
            nonNull: String!
            object: Object
            list: [Object]
          }

          type Object {
            a: String
            nonNull: String!
            object: Object
          }
        ');

        return IncrementalExecutor::create(
            $adapter,
            $schema,
            Parser::parse($query),
            $rootValue,
            null,
            [],
            null,
            Executor::getDefaultFieldResolver()
        )->doExecute();
    }

    /** @return list<mixed> */
    private function incrementalData(ExperimentalIncrementalExecutionResults $results): array
    {
        $data = [];
        foreach ($results->subsequentResults as $payload) {
            foreach ($payload['incremental'] ?? [] as $incremental) {
                $data[] = $incremental['data'];
            }
        }

        return $data;
    }
}
