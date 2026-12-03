<?php

declare(strict_types=1);

use Grazulex\LaravelChronotrace\Display\TestGenerators\PestTestGenerator;
use Grazulex\LaravelChronotrace\Models\TraceContext;
use Grazulex\LaravelChronotrace\Models\TraceData;
use Grazulex\LaravelChronotrace\Models\TraceRequest;
use Grazulex\LaravelChronotrace\Models\TraceResponse;

function generatorTrace(
    string $method = 'GET',
    string $url = 'http://localhost/orders/1',
    array $responseHeaders = [],
    array $cache = [],
    string $traceId = 'ct_generator_1',
    float $duration = 0.0,
): TraceData {
    return new TraceData(
        traceId: $traceId,
        timestamp: date('c'),
        environment: 'production',
        request: new TraceRequest($method, $url, [], [], [], [], null, [], 'agent', '127.0.0.1', microtime(true)),
        response: new TraceResponse(302, $responseHeaders, '', $duration, 0, microtime(true), null, []),
        context: new TraceContext('12', PHP_VERSION, [], []),
        cache: $cache,
    );
}

/**
 * Names of the functions called by a PHP source, ignoring strings and comments
 *
 * @return array<int, string>
 */
function calledFunctions(string $code): array
{
    $tokens = token_get_all($code, TOKEN_PARSE); // throws a ParseError on invalid PHP

    return array_values(array_map(
        fn (array $token): string => $token[1],
        array_filter($tokens, fn (string|array $token): bool => is_array($token) && $token[0] === T_STRING),
    ));
}

it('writes the recorded URL as an escaped string literal', function (): void {
    $code = app(PestTestGenerator::class)->buildTestContent(
        generatorTrace(url: "http://localhost/orders/x'.touch('pwned').'", duration: 0.5)
    );

    expect(calledFunctions($code))->not->toContain('touch')
        ->and($code)->toContain("it('trace replay for GET http://localhost/orders/x\\'.touch(\\'pwned\\').\\''")
        ->and($code)->toContain("\$this->get('/orders/x\\'.touch(\\'pwned\\').\\'')");
});

it('writes recorded response headers as escaped string literals', function (): void {
    $code = app(PestTestGenerator::class)->buildTestContent(
        generatorTrace(responseHeaders: ['location' => ["/next?x='.touch('pwned').'"]])
    );

    expect(calledFunctions($code))->not->toContain('touch')
        ->and($code)->toContain("assertHeader('location', '/next?x=\\'.touch(\\'pwned\\').\\'')");
});

it('keeps recorded cache keys inside their comment', function (string $key): void {
    $code = app(PestTestGenerator::class)->buildTestContent(
        generatorTrace(cache: [['type' => 'hit', 'key' => $key]])
    );

    expect(calledFunctions($code))->not->toContain('touch');
})->with([
    'newline' => ["search:\ntouch('pwned');\n//"],
    'carriage return' => ["search:\rtouch('pwned');\r//"],
    'closing tag' => ["search:?><?php touch('pwned'); ?>"],
]);

it('sanitizes the trace ID written in the doc block and the file name', function (): void {
    $dir = sys_get_temp_dir() . '/chronotrace_generator_' . bin2hex(random_bytes(4));
    $file = app(PestTestGenerator::class)->generate(generatorTrace(traceId: "a/../*/\ntouch('pwned');"), $dir);
    $code = (string) file_get_contents($file);
    unlink($file);
    rmdir($dir);

    expect(dirname($file))->toBe($dir)
        ->and(basename($file))->toMatch('/^ChronoTrace_[A-Za-z0-9_-]+_Test\.php$/')
        ->and(calledFunctions($code))->not->toContain('touch');
});

it('rejects an HTTP method that is not a request helper', function (string $method): void {
    app(PestTestGenerator::class)->buildTestContent(generatorTrace(method: $method));
})->with([
    'code' => ["X/*'.touch('pwned').'*/"],
    'unknown verb' => ['PROPFIND'],
])->throws(InvalidArgumentException::class);

it('accepts the standard HTTP methods', function (string $method): void {
    $code = app(PestTestGenerator::class)->buildTestContent(generatorTrace(method: $method));

    expect($code)->toContain('$this->' . strtolower($method) . "('/orders/1'");
})->with(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD']);
