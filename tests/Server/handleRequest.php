<?php declare(strict_types=1);

/** Handles one request in its own process and writes the response headers to STDERR, see HandleRequestTest. */

namespace GraphQL\Server;

use GraphQL\Executor\ExperimentalIncrementalExecutionResults;
use GraphQL\Executor\Promise\Adapter\ReactPromiseAdapter;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\Utils\BuildSchema;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{accept?: string, batch?: bool, buffers?: list<int>, configured?: bool, initialName?: string, fail?: bool, react?: bool} $scenario */
$scenario = json_decode($_SERVER['argv'][1], true, 512, JSON_THROW_ON_ERROR);

/**
 * Replaces the native function within this namespace, because the CLI does not keep headers.
 */
function header(string $header, bool $replace = true): void
{
    fwrite(STDERR, "{$header}\n");
}

$subsequentResults = static function () use ($scenario): \Generator {
    fwrite(STDERR, 'executed with ' . ob_get_level() . " output buffers\n");
    if ($scenario['fail'] ?? false) {
        throw new \Exception('Execution failed');
    }

    yield ['completed' => [['id' => '0']], 'hasNext' => false];
};

$config = ServerConfig::create()
    ->setSchema(BuildSchema::build('type Query { name: String }'))
    ->setRootValue(['name' => 'single'])
    ->setQueryBatching(true);
if ($scenario['configured'] ?? true) {
    $config->setExperimentalIncrementalExecutor(
        static fn (PromiseAdapter $promiseAdapter): Promise => $promiseAdapter->createFulfilled(
            new ExperimentalIncrementalExecutionResults(
                ['data' => ['name' => base64_decode($scenario['initialName'] ?? '', true)], 'hasNext' => true],
                $subsequentResults()
            )
        )
    );
}

if ($scenario['react'] ?? false) {
    $config->setPromiseAdapter(new ReactPromiseAdapter());
}

$_SERVER['HTTP_ACCEPT'] = $scenario['accept'] ?? '';
$operation = OperationParams::create(['query' => '{ name }']);

foreach ($scenario['buffers'] ?? [] as $flags) {
    ob_start(null, 0, $flags);
    echo 'earlier output';
}

try {
    (new StandardServer($config))->handleRequest($scenario['batch'] ?? false
        ? [$operation]
        : $operation);
} catch (\Throwable $exception) {
    fwrite(STDERR, get_class($exception) . "\n");
}
