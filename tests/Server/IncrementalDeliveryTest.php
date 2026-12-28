<?php declare(strict_types=1);

namespace GraphQL\Tests\Server;

use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use GraphQL\Executor\Promise\Adapter\ReactPromiseAdapter;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\GraphQL;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Server\Helper;
use GraphQL\Server\IncrementalDelivery;
use GraphQL\Server\OperationParams;
use GraphQL\Server\ServerConfig;
use GraphQL\Type\Schema;

use function Safe\json_encode;

final class IncrementalDeliveryTest extends ServerTestCase
{
    /** @dataProvider acceptHeaders */
    public function testNegotiatesThePayloadFormat(string $acceptHeader, bool $expected): void
    {
        self::assertSame($expected, IncrementalDelivery::isAcceptedBy($acceptHeader));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function acceptHeaders(): iterable
    {
        yield 'Apollo Client 4' => ['multipart/mixed;incrementalSpec=v0.2,application/graphql-response+json,application/json;q=0.9', true];
        yield 'whitespace, quotes and case' => ['application/json, Multipart/Mixed; IncrementalSpec="v0.2"; q=0.5', true];
        yield 'no header' => ['', false];
        yield 'any type' => ['*/*', false];
        yield 'only JSON' => ['application/json', false];
        yield 'unspecified format' => ['multipart/mixed', false];
        yield 'older format' => ['multipart/mixed;deferSpec=20220824', false];
        yield 'unknown version' => ['multipart/mixed;incrementalSpec=v0.3', false];
        yield 'refused format' => ['multipart/mixed;incrementalSpec=v0.2;q=0', false];
        yield 'invalid quality' => ['multipart/mixed;incrementalSpec=v0.2;q=2', false];
        yield 'version in another case' => ['multipart/mixed;incrementalSpec=V0.2', false];
        yield 'refused after a quoted comma' => ['multipart/mixed;incrementalSpec=v0.2;note="x,y";q=0', false];
        yield 'accepted after a quoted comma' => ['text/plain;note="x, \\"y",multipart/mixed;incrementalSpec=v0.2', true];
        yield 'within a quoted string' => ['application/json;note="x, multipart/mixed;incrementalSpec=v0.2, y"', false];
        yield 'escaped character' => ['multipart/mixed;incrementalSpec="v\\0.2"', true];
        yield 'unclosed quote' => ['multipart/mixed;incrementalSpec="v0.2', false];
        yield 'version of another type' => ['multipart/mixed,application/json;incrementalSpec=v0.2', false];
    }

    public function testEncodesPayloads(): void
    {
        $results = new ExperimentalIncrementalExecutionResults(
            ['data' => ['name' => 'Zoë'], 'pending' => [['id' => '0', 'path' => []]], 'hasNext' => true],
            [['completed' => [['id' => '0']], 'hasNext' => false]]
        );

        self::assertSame(
            [
                "\r\n---\r\nContent-Type: application/json; charset=utf-8\r\n\r\n"
                . '{"data":{"name":"Zoë"},"pending":[{"id":"0","path":[]}],"hasNext":true}'
                . "\r\n---",
                "\r\nContent-Type: application/json; charset=utf-8\r\n\r\n"
                . '{"completed":[{"id":"0"}],"hasNext":false}'
                . "\r\n---",
                "--\r\n",
            ],
            iterator_to_array(IncrementalDelivery::encode($results), false)
        );
    }

    public function testEncodesAPayloadBeforeTheNextOneIsExecuted(): void
    {
        /** @var \ArrayObject<int, string> $log */
        $log = new \ArrayObject();
        $execute = static function () use ($log): \Generator {
            $log[] = 'executed';
            yield ['hasNext' => false];
        };

        $chunks = IncrementalDelivery::encode(new ExperimentalIncrementalExecutionResults(['hasNext' => true], $execute()));

        self::assertStringEndsWith("\r\n---", $chunks->current());
        self::assertCount(0, $log);

        $chunks->next();
        self::assertCount(1, $log);
    }

    public function testAnnouncesTheEndIfTheExecutorDoesNot(): void
    {
        $chunks = iterator_to_array(IncrementalDelivery::encode(new ExperimentalIncrementalExecutionResults(['hasNext' => true], [])), false);

        self::assertCount(3, $chunks);
        self::assertStringContainsString('{"hasNext":false}', $chunks[1]);
        self::assertSame("--\r\n", $chunks[2]);
    }

    public function testStopsTheExecutionWhenTheChunksAreAbandoned(): void
    {
        /** @var \ArrayObject<int, string> $log */
        $log = new \ArrayObject();
        $execute = static function () use ($log): \Generator {
            try {
                yield ['hasNext' => true];
                yield ['hasNext' => false];
            } finally {
                $log[] = 'closed';
            }
        };

        $chunks = IncrementalDelivery::encode(new ExperimentalIncrementalExecutionResults(['hasNext' => true], $execute()));
        $chunks->next();
        self::assertCount(0, $log);

        unset($chunks);
        self::assertCount(1, $log);
    }

    public function testExecutesWithTheConfiguredExecutor(): void
    {
        $config = $this->config([['hasNext' => false]]);

        $results = (new Helper())->executeOperationIncrementally($config, OperationParams::create(['query' => '{ f1 }']));

        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);
        self::assertSame(['hasNext' => true], $results->initialResult);
        self::assertSame([['hasNext' => false]], [...$results->subsequentResults]);
    }

    public function testReturnsASingleResultWhenNothingIsDelivered(): void
    {
        $config = ServerConfig::create([
            'schema' => $this->buildSchema(),
            'experimentalIncrementalExecutor' => [GraphQL::class, 'promiseToExecute'],
        ]);

        $result = (new Helper())->executeOperationIncrementally($config, OperationParams::create(['query' => '{ f1 }']));

        self::assertInstanceOf(ExecutionResult::class, $result);
        self::assertSame(['data' => ['f1' => 'f1']], $result->toArray());
    }

    public function testDoesNotExecuteAnInvalidRequest(): void
    {
        $result = (new Helper())->executeOperationIncrementally($this->config([]), OperationParams::create([]));

        self::assertInstanceOf(ExecutionResult::class, $result);
        self::assertCount(1, $result->errors);
    }

    public function testFormatsErrorsLikeThoseOfASingleResult(): void
    {
        $error = new Error('Internal details', null, null, [], ['hero', 'name']);
        $alreadyFormatted = [['message' => 'Formatted by the executor']];
        $config = $this->config([[
            'incremental' => [['id' => '0', 'data' => ['name' => null], 'errors' => [$error]]],
            'completed' => [['id' => '0'], ['id' => '1', 'errors' => [$error]], ['id' => '2', 'errors' => $alreadyFormatted]],
            'hasNext' => false,
        ]], ['errors' => [$error], 'hasNext' => true])
            ->setErrorFormatter(static fn (\Throwable $error): array => ['message' => "Custom: {$error->getMessage()}"]);

        $results = (new Helper())->executeOperationIncrementally($config, OperationParams::create(['query' => '{ f1 }']));

        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);
        $formatted = [['message' => 'Custom: Internal details']];
        self::assertSame($formatted, $results->initialResult['errors']);
        self::assertSame(
            [[
                'incremental' => [['id' => '0', 'data' => ['name' => null], 'errors' => $formatted]],
                'completed' => [['id' => '0'], ['id' => '1', 'errors' => $formatted], ['id' => '2', 'errors' => $alreadyFormatted]],
                'hasNext' => false,
            ]],
            [...$results->subsequentResults]
        );
    }

    public function testFormatsOnlyTheErrorsThatAreNotFormattedYet(): void
    {
        $config = $this->config([], ['errors' => [['message' => 'Formatted by the executor'], new Error('Raw')], 'hasNext' => false]);

        $results = (new Helper())->executeOperationIncrementally($config, OperationParams::create(['query' => '{ f1 }']));

        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);
        self::assertSame([['message' => 'Formatted by the executor'], ['message' => 'Raw']], $results->initialResult['errors']);
    }

    public function testOmitsErrorsDiscardedByTheErrorsHandler(): void
    {
        $config = $this->config([], ['errors' => [new Error('Discarded')], 'hasNext' => false])
            ->setErrorsHandler(static fn (): array => []);

        $results = (new Helper())->executeOperationIncrementally($config, OperationParams::create(['query' => '{ f1 }']));

        self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);
        self::assertSame(['hasNext' => false], $results->initialResult);
    }

    public function testHidesInternalErrorsUnlessDebugging(): void
    {
        $error = Error::createLocatedError(new \Exception('Internal details'));

        $initialResult = function (int $debugFlag) use ($error): string {
            $results = (new Helper())->executeOperationIncrementally(
                $this->config([], ['errors' => [$error], 'hasNext' => false])->setDebugFlag($debugFlag),
                OperationParams::create(['query' => '{ f1 }'])
            );
            self::assertInstanceOf(ExperimentalIncrementalExecutionResults::class, $results);

            return json_encode($results->initialResult, JSON_THROW_ON_ERROR);
        };

        self::assertStringNotContainsString('Internal details', $initialResult(DebugFlag::NONE));
        self::assertStringContainsString('Internal details', $initialResult(DebugFlag::INCLUDE_DEBUG_MESSAGE));
    }

    public function testRequiresAnExecutor(): void
    {
        $this->expectExceptionObject(new InvariantViolation('An incremental executor is required for incremental delivery'));
        (new Helper())->executeOperationIncrementally(ServerConfig::create(), OperationParams::create([]));
    }

    public function testRequiresTheSyncPromiseAdapter(): void
    {
        $config = $this->config([])->setPromiseAdapter(new ReactPromiseAdapter());

        $this->expectExceptionObject(new InvariantViolation('Incremental delivery is only supported with SyncPromiseAdapter'));
        (new Helper())->executeOperationIncrementally($config, OperationParams::create([]));
    }

    /**
     * @param array<array<string, mixed>> $subsequentResults
     * @param array<string, mixed> $initialResult
     *
     * @throws InvariantViolation
     */
    private function config(array $subsequentResults, array $initialResult = ['hasNext' => true]): ServerConfig
    {
        return ServerConfig::create()
            ->setSchema($this->buildSchema())
            ->setExperimentalIncrementalExecutor(
                static fn (PromiseAdapter $promiseAdapter, Schema $schema, DocumentNode $source): Promise => $promiseAdapter->createFulfilled(
                    new ExperimentalIncrementalExecutionResults($initialResult, $subsequentResults)
                )
            );
    }
}
