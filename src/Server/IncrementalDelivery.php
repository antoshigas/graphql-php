<?php declare(strict_types=1);

namespace GraphQL\Server;

use GraphQL\Executor\ExperimentalIncrementalExecutionResults;

/**
 * Represents incremental results as a `multipart/mixed` HTTP response.
 *
 * @see https://github.com/graphql/graphql-over-http/blob/main/rfcs/IncrementalDelivery.md
 * @see \GraphQL\Tests\Server\IncrementalDeliveryTest
 */
class IncrementalDelivery
{
    /** Identifies the payload format of graphql-js v17, older formats are not compatible with it. */
    public const SPEC_VERSION = 'v0.2';

    public const CONTENT_TYPE = 'multipart/mixed; boundary="-"; incrementalSpec=' . self::SPEC_VERSION;

    /** JSON never contains a raw line break, so the delimiter can not occur within a payload. */
    protected const DELIMITER = "\r\n---";

    protected const PARAMETER = '\s*;\s*([^\s;,="]++)=("(?:[^"\\\\]|\\\\.)*+"|[^\s;,"]++)';

    /** Matches one media range after another and stops at the first malformed one. */
    protected const MEDIA_RANGE = '~\G[\s,]*+([^\s;,"]++)((?:' . self::PARAMETER . ')*+)\s*+(?:,|$)~D';

    protected const POSITIVE_QUALITY = '~^(?:0\.(?!0*$)\d{1,3}|1(?:\.0{0,3})?)$~D';

    /** Clients have to ask for the exact payload format, because they could not read another one. */
    public static function isAcceptedBy(string $acceptHeader): bool
    {
        preg_match_all(self::MEDIA_RANGE, $acceptHeader, $mediaRanges, PREG_SET_ORDER);

        foreach ($mediaRanges as [, $type, $parameterList]) {
            $parameters = static::parseParameters($parameterList);

            if (strtolower($type) === 'multipart/mixed'
                && ($parameters['incrementalspec'] ?? null) === self::SPEC_VERSION
                && preg_match(self::POSITIVE_QUALITY, $parameters['q'] ?? '1') === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    protected static function parseParameters(string $parameterList): array
    {
        preg_match_all('~' . self::PARAMETER . '~', $parameterList, $matches, PREG_SET_ORDER);

        $parameters = [];
        foreach ($matches as [, $name, $value]) {
            $parameters[strtolower($name)] = $value[0] === '"'
                ? (string) preg_replace('~\\\\(.)~s', '$1', substr($value, 1, -1))
                : $value;
        }

        return $parameters;
    }

    /**
     * Yields the chunks of the response body, each of them should be sent immediately.
     *
     * A client can process a payload only after it received the delimiter that follows.
     * Thus, each chunk ends with a delimiter instead of starting with one.
     *
     * An exception during the execution leaves the body without its closing delimiter.
     * This allows clients to recognize that the response is incomplete.
     *
     * @throws \JsonException
     *
     * @return \Generator<int, string>
     */
    public static function encode(ExperimentalIncrementalExecutionResults $results): \Generator
    {
        yield self::DELIMITER . static::encodePart($results->initialResult);
        $hasNext = $results->initialResult['hasNext'] ?? true;

        foreach ($results->subsequentResults as $payload) {
            yield static::encodePart($payload);
            $hasNext = $payload['hasNext'] ?? true;
        }

        // Clients keep waiting until they are told that nothing follows.
        if ($hasNext !== false) {
            yield static::encodePart(['hasNext' => false]);
        }

        yield "--\r\n";
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws \JsonException
     */
    protected static function encodePart(array $payload): string
    {
        return "\r\nContent-Type: application/json; charset=utf-8\r\n\r\n"
            . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            . self::DELIMITER;
    }
}
