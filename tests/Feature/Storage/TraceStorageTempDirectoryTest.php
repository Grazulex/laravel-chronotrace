<?php

declare(strict_types=1);

use Grazulex\LaravelChronotrace\Models\TraceContext;
use Grazulex\LaravelChronotrace\Models\TraceData;
use Grazulex\LaravelChronotrace\Models\TraceRequest;
use Grazulex\LaravelChronotrace\Models\TraceResponse;
use Grazulex\LaravelChronotrace\Storage\TraceStorage;
use Illuminate\Support\Facades\Storage;

it('does not extract or build bundles in predictable temp directories', function (): void {
    Storage::fake('local');
    $traceId = 'ct_tempdir_' . bin2hex(random_bytes(4));

    $planted = [
        sys_get_temp_dir() . '/chronotrace_' . $traceId,
        sys_get_temp_dir() . '/chronotrace_read_' . $traceId,
    ];
    foreach ($planted as $dir) {
        mkdir($dir, 0777);
        file_put_contents($dir . '/planted', 'x');
    }

    $storage = app(TraceStorage::class);
    $storage->store(new TraceData(
        traceId: $traceId,
        timestamp: date('c'),
        environment: 'testing',
        request: new TraceRequest('GET', 'http://localhost/', [], [], [], [], null, [], '', '', microtime(true)),
        response: new TraceResponse(200, [], 'body', 0.1, 0, microtime(true), null, []),
        context: new TraceContext('12', PHP_VERSION, [], []),
    ));
    $trace = $storage->retrieve($traceId);

    $leftovers = array_map(fn (string $dir): array => array_values(array_diff((array) scandir($dir), ['.', '..'])), $planted);
    foreach ($planted as $dir) {
        @unlink($dir . '/planted');
        @rmdir($dir);
    }

    expect($trace)->toBeInstanceOf(TraceData::class)
        ->and($trace->response->content)->toBe('body')
        // the planted directories were neither used nor removed
        ->and($leftovers)->toBe([['planted'], ['planted']]);
});
