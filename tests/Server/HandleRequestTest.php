<?php declare(strict_types=1);

namespace GraphQL\Tests\Server;

use PHPUnit\Framework\TestCase;

use function Safe\json_encode;
use function Safe\stream_get_contents;

/**
 * Covers what only a separate process can observe: the headers and the actual output.
 */
final class HandleRequestTest extends TestCase
{
    private const INCREMENTAL = 'multipart/mixed;incrementalSpec=v0.2';

    private const INCREMENTAL_HEADER = 'Content-Type: multipart/mixed; boundary="-"; incrementalSpec=v0.2';

    private const JSON_HEADER = 'Content-Type: application/json;charset=utf-8';

    private const SINGLE_RESULT = '{"data":{"name":"single"}}';

    public function testDeliversIncrementally(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => self::INCREMENTAL]);

        self::assertStringStartsWith("\r\n---\r\nContent-Type: application/json", $body);
        self::assertStringContainsString('{"completed":[{"id":"0"}],"hasNext":false}', $body);
        self::assertStringEndsWith("\r\n-----\r\n", $body);
        self::assertStringContainsString(self::INCREMENTAL_HEADER, $log);
        self::assertStringContainsString('X-Accel-Buffering: no', $log);
        self::assertStringContainsString('Vary: Accept', $log);
    }

    public function testDiscardsOutputBuffers(): void
    {
        [$body, $log] = $this->handleRequest([
            'accept' => self::INCREMENTAL,
            'buffers' => [PHP_OUTPUT_HANDLER_STDFLAGS, PHP_OUTPUT_HANDLER_STDFLAGS],
        ]);

        self::assertStringStartsWith("\r\n---\r\n", $body);
        self::assertStringContainsString('executed with 0 output buffers', $log);
    }

    public function testToleratesAnOutputBufferThatCanNotBeRemoved(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => self::INCREMENTAL, 'buffers' => [0]]);

        self::assertStringEndsWith("\r\n-----\r\n", $body);
        self::assertStringNotContainsString('Notice', $body . $log);
    }

    public function testSendsASingleResultToOtherClients(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => 'application/json']);

        self::assertSame(self::SINGLE_RESULT, $body);
        self::assertStringContainsString(self::JSON_HEADER, $log);
        self::assertStringContainsString('Vary: Accept', $log);
        self::assertStringNotContainsString('executed', $log);
    }

    public function testSendsASingleResultWithAnotherPromiseAdapter(): void
    {
        [$body] = $this->handleRequest(['accept' => self::INCREMENTAL, 'react' => true]);

        self::assertSame(self::SINGLE_RESULT, $body);
    }

    public function testSendsSingleResultsForABatch(): void
    {
        [$body] = $this->handleRequest(['accept' => self::INCREMENTAL, 'batch' => true]);

        self::assertSame('[' . self::SINGLE_RESULT . ']', $body);
    }

    public function testChangesNothingWithoutAnIncrementalExecutor(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => self::INCREMENTAL, 'configured' => false]);

        self::assertSame(self::SINGLE_RESULT, $body);
        self::assertStringContainsString(self::JSON_HEADER, $log);
        self::assertStringNotContainsString('Vary', $log);
    }

    public function testSendsNothingIfTheInitialResultCanNotBeEncoded(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => self::INCREMENTAL, 'initialName' => base64_encode("\xB1")]);

        self::assertSame('', $body);
        self::assertStringContainsString('JsonException', $log);
        self::assertStringNotContainsString(self::INCREMENTAL_HEADER, $log);
    }

    public function testLeavesTheResponseIncompleteIfTheExecutionFails(): void
    {
        [$body, $log] = $this->handleRequest(['accept' => self::INCREMENTAL, 'fail' => true]);

        self::assertStringContainsString('"hasNext":true', $body);
        self::assertStringEndsNotWith("--\r\n", $body);
        self::assertStringContainsString('Exception', $log);
    }

    /**
     * @param array<string, mixed> $scenario
     *
     * @throws \Exception
     *
     * @return array{string, string} the response body, and the log with the headers
     */
    private function handleRequest(array $scenario): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/handleRequest.php', json_encode($scenario)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        assert(is_resource($process) && isset($pipes[1], $pipes[2]));
        $body = stream_get_contents($pipes[1]);
        $log = stream_get_contents($pipes[2]);
        proc_close($process);

        return [$body, $log];
    }
}
