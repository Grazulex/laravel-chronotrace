<?php

use Grazulex\LaravelChronotrace\Models\TraceContext;
use Grazulex\LaravelChronotrace\Models\TraceData;
use Grazulex\LaravelChronotrace\Models\TraceRequest;
use Grazulex\LaravelChronotrace\Models\TraceResponse;
use Grazulex\LaravelChronotrace\Storage\TraceStorage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

function storeListableTrace(string $traceId, string $environment, string $method, string $url, int $storedAt): void
{
    $storage = app(TraceStorage::class);

    $path = $storage->store(new TraceData(
        traceId: $traceId,
        timestamp: date('c', $storedAt),
        environment: $environment,
        request: new TraceRequest(
            method: $method,
            url: $url,
            headers: [],
            query: [],
            input: [],
            files: [],
            user: null,
            session: [],
            userAgent: 'Test Agent',
            ip: '127.0.0.1',
            timestamp: (float) $storedAt
        ),
        response: new TraceResponse(
            status: 200,
            headers: [],
            content: '{}',
            duration: 10.0,
            memoryUsage: 1024,
            timestamp: (float) $storedAt,
            exception: null,
            cookies: []
        ),
        context: new TraceContext(
            laravel_version: '12.0',
            php_version: '8.4',
            config: [],
            env_vars: [],
            git_commit: '',
            branch: '',
            packages: [],
            middlewares: [],
            providers: []
        ),
    ));

    touch(Storage::disk('local')->path($path), $storedAt);
    clearstatcache();
}

beforeEach(function (): void {
    Storage::fake('local');
    config(['chronotrace.storage' => 'local']);
    $this->app->forgetInstance(TraceStorage::class);

    $this->now = time();
    storeListableTrace('ct_orders_new', 'production', 'POST', '/api/orders', $this->now - 3600);
    storeListableTrace('ct_users_mid', 'staging', 'GET', '/api/users/42', $this->now - 3 * 86400);
    storeListableTrace('ct_orders_old', 'production', 'GET', '/api/orders/7', $this->now - 10 * 86400);
});

it('lists every trace without filters', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true])
        ->expectsOutputToContain('ct_orders_new')
        ->expectsOutputToContain('ct_users_mid')
        ->expectsOutputToContain('ct_orders_old')
        ->expectsOutput('Showing 20 of 3 traces.')
        ->assertExitCode(0);
});

it('filters traces stored since a date', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--since' => '2 days ago'])
        ->expectsOutputToContain('ct_orders_new')
        ->doesntExpectOutputToContain('ct_users_mid')
        ->doesntExpectOutputToContain('ct_orders_old')
        ->expectsOutput('Showing 20 of 1 traces.')
        ->assertExitCode(0);
});

it('filters traces stored before a date', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--before' => '2 days ago'])
        ->doesntExpectOutputToContain('ct_orders_new')
        ->expectsOutputToContain('ct_users_mid')
        ->expectsOutputToContain('ct_orders_old')
        ->expectsOutput('Showing 20 of 2 traces.')
        ->assertExitCode(0);
});

it('combines --since and --before', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--since' => '5 days ago', '--before' => '1 day ago'])
        ->doesntExpectOutputToContain('ct_orders_new')
        ->expectsOutputToContain('ct_users_mid')
        ->doesntExpectOutputToContain('ct_orders_old')
        ->assertExitCode(0);
});

it('filters traces by environment', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--environment' => 'Production'])
        ->expectsOutputToContain('ct_orders_new')
        ->doesntExpectOutputToContain('ct_users_mid')
        ->expectsOutputToContain('ct_orders_old')
        ->expectsOutput('Showing 20 of 2 traces.')
        ->assertExitCode(0);
});

it('filters traces by text in the URL or method', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--filter' => 'users/42'])
        ->doesntExpectOutputToContain('ct_orders_new')
        ->expectsOutputToContain('ct_users_mid')
        ->doesntExpectOutputToContain('ct_orders_old')
        ->assertExitCode(0);

    $this->artisan('chronotrace:list', ['--full-id' => true, '--filter' => 'post /api'])
        ->expectsOutputToContain('ct_orders_new')
        ->doesntExpectOutputToContain('ct_users_mid')
        ->doesntExpectOutputToContain('ct_orders_old')
        ->assertExitCode(0);
});

it('filters traces by text in the trace ID', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--filter' => 'ORDERS_OLD'])
        ->doesntExpectOutputToContain('ct_orders_new')
        ->expectsOutputToContain('ct_orders_old')
        ->expectsOutput('Showing 20 of 1 traces.')
        ->assertExitCode(0);
});

it('combines environment and text filters', function (): void {
    $this->artisan('chronotrace:list', ['--full-id' => true, '--environment' => 'production', '--filter' => 'GET'])
        ->doesntExpectOutputToContain('ct_orders_new')
        ->doesntExpectOutputToContain('ct_users_mid')
        ->expectsOutputToContain('ct_orders_old')
        ->assertExitCode(0);
});

it('warns when no trace matches the filters', function (): void {
    $this->artisan('chronotrace:list', ['--environment' => 'local'])
        ->expectsOutput('No traces match the given filters.')
        ->assertExitCode(0);
});

it('outputs traces as JSON', function (): void {
    // The JSON is written in one call and a PendingCommand matches at most one
    // expected substring per write, so check the decoded output instead.
    $exitCode = Artisan::call('chronotrace:list', ['--format' => 'json', '--environment' => 'staging']);
    $traces = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($traces)->toHaveCount(1)
        ->and($traces[0])->toHaveKeys(['trace_id', 'path', 'size', 'created_at'])
        ->and($traces[0]['trace_id'])->toBe('ct_users_mid')
        ->and($traces[0]['size'])->toBeInt()
        ->and($traces[0]['created_at'])->toBe(date('c', $this->now - 3 * 86400));
});

it('outputs an empty JSON array when nothing matches', function (): void {
    $this->artisan('chronotrace:list', ['--format' => 'json', '--filter' => 'nothing-matches'])
        ->expectsOutput('[]')
        ->assertExitCode(0);
});

it('outputs traces as CSV', function (): void {
    $date = date('Y-m-d');

    $this->artisan('chronotrace:list', ['--format' => 'csv', '--filter' => 'orders'])
        ->doesntExpectOutput('Listing stored traces...')
        ->expectsOutput('trace_id,path,size,created_at')
        ->expectsOutputToContain("ct_orders_new,traces/{$date}/ct_orders_new.zip,")
        ->expectsOutputToContain("ct_orders_old,traces/{$date}/ct_orders_old.zip,")
        ->doesntExpectOutputToContain('ct_users_mid')
        ->assertExitCode(0);
});

it('applies the limit to machine-readable output', function (): void {
    $this->artisan('chronotrace:list', ['--format' => 'csv', '--limit' => 1])
        ->expectsOutputToContain('ct_orders_new')
        ->doesntExpectOutputToContain('ct_users_mid')
        ->doesntExpectOutputToContain('ct_orders_old')
        ->assertExitCode(0);
});

it('rejects an unknown format', function (): void {
    $this->artisan('chronotrace:list', ['--format' => 'xml'])
        ->expectsOutput('Invalid format "xml". Use one of: table, json, csv.')
        ->assertExitCode(1);
});

it('rejects an invalid date', function (): void {
    $this->artisan('chronotrace:list', ['--since' => 'not a date at all'])
        ->expectsOutput('Invalid --since date "not a date at all".')
        ->assertExitCode(1);
});
