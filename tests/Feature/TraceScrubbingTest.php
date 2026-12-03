<?php

declare(strict_types=1);

use Grazulex\LaravelChronotrace\Middleware\ChronoTraceMiddleware;
use Grazulex\LaravelChronotrace\Models\TraceData;
use Grazulex\LaravelChronotrace\Services\PIIScrubber;
use Grazulex\LaravelChronotrace\Storage\TraceStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config([
        'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
        'chronotrace.enabled' => true,
        'chronotrace.debug' => false,
        'chronotrace.async_storage' => false,
        'chronotrace.mode' => 'record_on_error',
    ]);
});

function storedTrace(): TraceData
{
    $storage = app(TraceStorage::class);
    $traces = $storage->list();
    expect($traces)->toHaveCount(1);

    $trace = $storage->retrieve($traces[0]['trace_id']);
    expect($trace)->toBeInstanceOf(TraceData::class);

    return $trace;
}

it('masks credential request headers', function (): void {
    Route::middleware(['web', ChronoTraceMiddleware::class])->get('/boom', fn () => throw new RuntimeException('boom'));

    $this->withHeaders([
        'Authorization' => 'Bearer user-token',
        'Cookie' => 'laravel_session=session-id',
        'X-CSRF-TOKEN' => 'csrf-value',
        'X-Api-Key' => 'api-key-value',
        'Accept' => 'application/json',
    ])->get('/boom');

    $headers = storedTrace()->request->headers;
    $serialized = json_encode($headers);

    expect($headers['authorization'])->toBe(['[SCRUBBED]'])
        ->and($headers['cookie'])->toBe(['[SCRUBBED]'])
        ->and($headers['x-csrf-token'])->toBe(['[SCRUBBED]'])
        ->and($headers['x-api-key'])->toBe(['[SCRUBBED]'])
        ->and($headers['accept'])->toBe(['application/json'])
        ->and($serialized)->not->toContain('user-token')
        ->and($serialized)->not->toContain('session-id');
});

it('masks the query string, response cookies, JSON response body and SQL bindings', function (): void {
    Route::middleware(['web', ChronoTraceMiddleware::class])->get('/login-link', function () {
        DB::select('select ? as email', ['alice@example.com']);

        return response()->json(['access_token' => 'issued-token', 'data' => ['id' => 1]], 500)
            ->withCookie(cookie('remember_web', 'cookie-value'));
    });

    $this->get('/login-link?token=reset-value&password=pw-value&page=2');

    $trace = storedTrace();
    $serialized = json_encode($trace->toArray());

    expect($trace->request->url)->toBe('http://localhost/login-link?page=2&password=[SCRUBBED]&token=[SCRUBBED]')
        ->and($trace->request->query)->toBe(['token' => '[SCRUBBED]', 'password' => '[SCRUBBED]', 'page' => '2'])
        ->and($trace->response->headers['set-cookie'])->each->toBe('[SCRUBBED]')
        ->and(json_decode($trace->response->content, true))->toBe(['access_token' => '[SCRUBBED]', 'data' => ['id' => 1]])
        ->and(collect($trace->database)->firstWhere('type', 'query')['bindings'])->toBe(['[SCRUBBED]'])
        ->and($serialized)->not->toContain('reset-value')
        ->and($serialized)->not->toContain('pw-value')
        ->and($serialized)->not->toContain('issued-token')
        ->and($serialized)->not->toContain('cookie-value')
        ->and($serialized)->not->toContain('alice@example.com');
});

it('masks sensitive outgoing HTTP headers and query parameters using the configured fields', function (): void {
    Http::fake(['*' => Http::response('ok')]);
    Route::middleware(['web', ChronoTraceMiddleware::class])->get('/outgoing', function (): void {
        Http::withHeaders(['PRIVATE-TOKEN' => 'gitlab-value', 'Accept' => 'text/plain'])
            ->get('https://api.example.com/v1?Token=upper-value&client_secret=cs-value&page=1');

        abort(500);
    });

    $this->get('/outgoing');

    $sending = collect(storedTrace()->http)->firstWhere('type', 'request_sending');

    expect($sending['headers']['PRIVATE-TOKEN'])->toBe(['[SCRUBBED]'])
        ->and($sending['headers']['Accept'])->toBe(['text/plain'])
        ->and($sending['url'])->toBe('https://api.example.com/v1?Token=[SCRUBBED]&client_secret=[SCRUBBED]&page=1');
});

it('masks array values of sensitive keys', function (): void {
    $scrubbed = app(PIIScrubber::class)->scrubArray([
        'password' => ['hunter2'],
        'api_token' => ['value' => 'tok'],
        'profile' => ['name' => 'Bob', 'secret' => 's'],
    ]);

    expect($scrubbed)->toBe([
        'password' => '[SCRUBBED]',
        'api_token' => '[SCRUBBED]',
        'profile' => ['name' => 'Bob', 'secret' => '[SCRUBBED]'],
    ]);
});

it('masks nested and indexed query parameters', function (): void {
    $url = app(PIIScrubber::class)->scrubUrl('https://example.com/a?user%5Bpassword%5D=x&tokens[]=y&q=z#frag');

    expect($url)->toBe('https://example.com/a?user%5Bpassword%5D=[SCRUBBED]&tokens[]=[SCRUBBED]&q=z#frag');
});

it('masks emails in exception messages', function (): void {
    Route::middleware(['web', ChronoTraceMiddleware::class])->get('/boom', fn () => throw new RuntimeException('Duplicate entry alice@example.com'));

    $this->get('/boom');

    expect(storedTrace()->toArray()['response']['exception'] ?? '')->not->toContain('alice@example.com');
});
