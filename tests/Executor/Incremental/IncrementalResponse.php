<?php declare(strict_types=1);

namespace GraphQL\Tests\Executor\Incremental;

use GraphQL\Error\Error;
use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use PHPUnit\Framework\Assert;

/**
 * Reads the payloads of an incremental response like a client, and checks that they follow the protocol.
 */
final class IncrementalResponse
{
    /** @var array<string, mixed> */
    public array $initialResult;

    /** @var \Iterator<int, array<string, mixed>> */
    private \Iterator $payloads;

    private bool $isStarted = false;

    /** @var array<string, true> */
    private array $pendingIds = [];

    private bool $hasNext;

    public function __construct(ExperimentalIncrementalExecutionResults $results)
    {
        assert($results->subsequentResults instanceof \Iterator);
        $this->payloads = $results->subsequentResults;
        $this->initialResult = self::toArray($results->initialResult);
        $this->track($this->initialResult);
    }

    /** @return array<string, mixed>|null */
    public function next(): ?array
    {
        if ($this->isStarted) {
            $this->payloads->next();
        }

        $this->isStarted = true;

        if (! $this->payloads->valid()) {
            Assert::assertFalse($this->hasNext, 'The last payload must announce the end.');
            Assert::assertSame([], $this->pendingIds, 'All pending fragments must be completed.');

            return null;
        }

        Assert::assertTrue($this->hasNext, 'There must be no payload after the end.');
        $payload = self::toArray($this->payloads->current());
        $this->track($payload);

        return $payload;
    }

    /**
     * GraphQL.js sends everything that is ready at the same time in one payload, we send each fragment as soon as it is ready.
     * Reads until as many fragments are completed as expected, and compares the merged payloads.
     *
     * @param array<string, mixed> $expected
     *
     * @throws \JsonException
     */
    public function assertNext(array $expected): void
    {
        $payloads = [];
        do {
            $payload = $this->next();
            Assert::assertNotNull($payload, 'Expected another payload.');
            $payloads[] = $payload;
            $merged = self::merge($payloads);
        } while (count($merged['completed'] ?? []) < count($expected['completed'] ?? []));

        self::assertSamePayload($expected, $merged);
    }

    /**
     * Compares the next payloads one by one, without merging them.
     *
     * @param list<array<string, mixed>> $expected
     *
     * @throws \JsonException
     */
    public function assertPayloads(array $expected): void
    {
        foreach ($expected as $payload) {
            $actual = $this->next();
            Assert::assertNotNull($actual, 'Expected another payload.');
            self::assertSamePayload($payload, $actual);
        }
    }

    public function assertFinished(): void
    {
        Assert::assertNull($this->next());
    }

    /**
     * @param array<mixed> $expected
     * @param array<mixed> $actual
     *
     * @throws \JsonException
     */
    public static function assertSamePayload(array $expected, array $actual): void
    {
        Assert::assertSame(self::print(self::toArray($expected)), self::print($actual));
    }

    /**
     * @param list<array<string, mixed>> $payloads
     *
     * @return array<string, mixed>
     */
    private static function merge(array $payloads): array
    {
        $merged = [];
        foreach ($payloads as $payload) {
            foreach (['pending', 'incremental', 'completed'] as $key) {
                if (isset($payload[$key])) {
                    $merged[$key] = [...$merged[$key] ?? [], ...$payload[$key]];
                }
            }

            $merged['hasNext'] = $payload['hasNext'];
        }

        return $merged;
    }

    /**
     * Converts to what a client decodes, but keeps empty objects distinguishable from empty lists.
     *
     * @param array<mixed> $payload
     *
     * @return array<string, mixed>
     */
    public static function toArray(array $payload): array
    {
        array_walk_recursive($payload, static function (&$value): void {
            if ($value instanceof Error) {
                $value = [
                    'message' => $value->getMessage(),
                    'locations' => array_map(static fn ($location): array => $location->toArray(), $value->getLocations()),
                    'path' => $value->getPath(),
                ];
            }
        });

        return $payload;
    }

    /**
     * @param array<mixed> $payload
     *
     * @throws \JsonException
     */
    private static function print(array $payload): string
    {
        $sort = static function (array $value) use (&$sort): array {
            if (array_keys($value) !== array_keys(array_keys($value))) {
                ksort($value);
            }

            return array_map(static fn ($item) => is_array($item) ? $sort($item) : $item, $value);
        };

        return json_encode($sort($payload), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    private function track(array $payload): void
    {
        foreach ($payload['pending'] ?? [] as $pending) {
            Assert::assertArrayNotHasKey($pending['id'], $this->pendingIds, 'Ids must be unique.');
            $this->pendingIds[$pending['id']] = true;
        }

        foreach ($payload['incremental'] ?? [] as $incremental) {
            Assert::assertArrayHasKey($incremental['id'], $this->pendingIds, 'Data must belong to a pending fragment.');
        }

        foreach ($payload['completed'] ?? [] as $completed) {
            Assert::assertArrayHasKey($completed['id'], $this->pendingIds, 'Only pending fragments can be completed.');
            unset($this->pendingIds[$completed['id']]);
        }

        $this->hasNext = $payload['hasNext'];
    }
}
