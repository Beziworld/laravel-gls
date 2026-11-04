<?php

declare(strict_types=1);

use Beziworld\Gls\Tests\TestCase;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(TestCase::class)->in('Unit', 'Feature');

/**
 * Fakes ADE WebAPI by operation name (taken from the SOAPAction header).
 *
 * Each entry is a response body (HTTP 200), a faked response or a list of
 * them returned in sequence (the last item of a list is repeated), or a
 * closure such as Http::failedConnection(). adeLogin
 * answers with the session "SESSION-1" unless defined.
 *
 * @param array<string, string|PromiseInterface|Closure|list<string|PromiseInterface|Closure>> $responses
 */
function fakeAde(array $responses = []): void
{
    $responses += ['adeLogin' => TestCase::returning('adeLogin', '<session>SESSION-1</session>')];
    $counters = [];

    Http::preventStrayRequests();
    Http::fake(['ade-test.gls-poland.com/*' => static function (Request $request) use ($responses, &$counters): mixed {
        $operation = adeOperation($request);
        $stub = $responses[$operation] ?? TestCase::fault('err_test_unexpected_operation', $operation, $operation);

        if (is_array($stub)) {
            $index = $counters[$operation] = ($counters[$operation] ?? -1) + 1;
            $stub = $stub[min($index, count($stub) - 1)];
        }

        if ($stub instanceof Closure) {
            return $stub($request);
        }

        return is_string($stub) ? Http::response($stub, str_contains($stub, ':Fault>') ? 500 : 200) : $stub;
    }]);
}

/**
 * Operation name of a recorded request.
 */
function adeOperation(Request $request): string
{
    $action = trim($request->header('SOAPAction')[0] ?? '', '"');

    return substr($action, (int) strrpos($action, '#') + 1);
}

/**
 * XPath over a recorded request, with "ns1" bound to the ADE namespace.
 */
function xpathOf(Request $request): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadXML($request->body());
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('ns1', TestCase::ENDPOINT);

    return $xpath;
}

/**
 * Text of the first node matching a path below the operation element of a request.
 */
function sentText(Request $request, string $path): string
{
    return (string) xpathOf($request)->evaluate('string(/*/*/ns1:' . adeOperation($request) . '/' . $path . ')');
}

/**
 * Number of nodes matching a path below the operation element of a request.
 */
function sentCount(Request $request, string $path): int
{
    return (int) xpathOf($request)->evaluate('count(/*/*/ns1:' . adeOperation($request) . '/' . $path . ')');
}

/**
 * Requests sent for an operation.
 *
 * @return list<Request>
 */
function sentFor(string $operation): array
{
    return array_values(array_map(
        static fn(array $pair): Request => $pair[0],
        Http::recorded(static fn(Request $request): bool => adeOperation($request) === $operation)->all(),
    ));
}
