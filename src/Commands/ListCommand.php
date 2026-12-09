<?php

namespace Grazulex\LaravelChronotrace\Commands;

use Exception;
use Grazulex\LaravelChronotrace\Storage\TraceStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Output\OutputInterface;

class ListCommand extends Command
{
    private const array FORMATS = ['table', 'json', 'csv'];

    protected $signature = 'chronotrace:list {--limit=20}
        {--full-id : Show full trace IDs instead of truncated}
        {--since= : Only show traces stored at or after this date (e.g. "2026-01-31", "yesterday", "2 hours ago")}
        {--before= : Only show traces stored before this date}
        {--environment= : Only show traces recorded in this environment (e.g. production)}
        {--filter= : Only show traces whose ID, HTTP method or URL contains this text (case-insensitive)}
        {--format=table : Output format: table, json or csv}';

    protected $description = 'List stored traces';

    public function handle(TraceStorage $storage): int
    {
        $limit = (int) $this->option('limit');
        $showFullId = (bool) $this->option('full-id');

        $format = strtolower($this->stringOption('format') ?? 'table');
        if (! in_array($format, self::FORMATS, true)) {
            $this->error("Invalid format \"{$format}\". Use one of: " . implode(', ', self::FORMATS) . '.');

            return Command::FAILURE;
        }

        try {
            $since = $this->dateOption('since');
            $before = $this->dateOption('before');
        } catch (Exception $e) {
            $this->error($e->getMessage());

            return Command::FAILURE;
        }

        $environment = $this->stringOption('environment');
        $filter = $this->stringOption('filter');
        $hasFilters = $since !== null || $before !== null || $environment !== null || $filter !== null;

        if ($format === 'table') {
            $this->info('Listing stored traces...');
        }

        try {
            $traces = $storage->list();

            if ($hasFilters) {
                $traces = array_values(array_filter(
                    $traces,
                    fn (mixed $trace): bool => is_array($trace)
                        && $this->matches($trace, $storage, $since, $before, $environment, $filter)
                ));
            }

            if ($format !== 'table') {
                $this->writeMachineOutput($format, array_slice($traces, 0, max(0, $limit)));

                return Command::SUCCESS;
            }

            if ($traces === []) {
                $this->warn($hasFilters ? 'No traces match the given filters.' : 'No traces found.');

                return Command::SUCCESS;
            }

            $this->table(
                ['Trace ID', 'Size', 'Created At'],
                array_slice(array_map(function (mixed $trace) use ($showFullId): array {
                    if (! is_array($trace)) {
                        return ['Unknown', 'Unknown', 'Unknown'];
                    }

                    $timestamp = is_numeric($trace['created_at']) ? (int) $trace['created_at'] : time();
                    $traceId = isset($trace['trace_id']) && is_string($trace['trace_id']) ? $trace['trace_id'] : 'unknown';

                    return [
                        $showFullId ? $traceId : substr($traceId, 0, 8) . '...',
                        number_format($trace['size']) . ' bytes',
                        date('Y-m-d H:i:s', $timestamp),
                    ];
                }, $traces), 0, $limit)
            );

            $total = count($traces);
            $this->info("Showing {$limit} of {$total} traces.");
        } catch (Exception $e) {
            $this->error("Failed to list traces: {$e->getMessage()}");

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * @param  array<mixed>  $trace
     */
    private function matches(
        array $trace,
        TraceStorage $storage,
        ?int $since,
        ?int $before,
        ?string $environment,
        ?string $filter,
    ): bool {
        $createdAt = is_numeric($trace['created_at'] ?? null) ? (int) $trace['created_at'] : null;

        if ($since !== null && ($createdAt === null || $createdAt < $since)) {
            return false;
        }

        if ($before !== null && ($createdAt === null || $createdAt >= $before)) {
            return false;
        }

        if ($environment === null && $filter === null) {
            return true;
        }

        $traceId = is_string($trace['trace_id'] ?? null) ? $trace['trace_id'] : '';

        // A match on the trace ID alone avoids reading the bundle
        // ($filter is necessarily set when $environment is null at this point)
        if ($environment === null && stripos($traceId, $filter) !== false) {
            return true;
        }

        $path = $trace['path'] ?? null;
        $manifest = is_string($path) ? $storage->readManifest($path) : null;
        if ($manifest === null) {
            return false;
        }

        if ($environment !== null) {
            $traceEnvironment = is_string($manifest['environment'] ?? null) ? $manifest['environment'] : '';
            if (strcasecmp($traceEnvironment, $environment) !== 0) {
                return false;
            }
        }

        if ($filter !== null) {
            $request = is_array($manifest['request'] ?? null) ? $manifest['request'] : [];
            $method = is_string($request['method'] ?? null) ? $request['method'] : '';
            $url = is_string($request['url'] ?? null) ? $request['url'] : '';

            foreach ([$traceId, $method, $url, trim("{$method} {$url}")] as $haystack) {
                if ($haystack !== '' && stripos($haystack, $filter) !== false) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @param  array<mixed>  $traces
     */
    private function writeMachineOutput(string $format, array $traces): void
    {
        $rows = [];
        foreach ($traces as $trace) {
            if (! is_array($trace)) {
                continue;
            }

            $rows[] = [
                'trace_id' => is_string($trace['trace_id'] ?? null) ? $trace['trace_id'] : 'unknown',
                'path' => is_string($trace['path'] ?? null) ? $trace['path'] : null,
                'size' => is_numeric($trace['size'] ?? null) ? (int) $trace['size'] : null,
                'created_at' => is_numeric($trace['created_at'] ?? null) ? date('c', (int) $trace['created_at']) : null,
            ];
        }

        if ($format === 'json') {
            $this->output->writeln(
                json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );

            return;
        }

        $this->output->writeln($this->csvLine(['trace_id', 'path', 'size', 'created_at']), OutputInterface::OUTPUT_RAW);
        foreach ($rows as $row) {
            $this->output->writeln($this->csvLine(array_values($row)), OutputInterface::OUTPUT_RAW);
        }
    }

    /**
     * @param  array<int, string|int|null>  $fields
     */
    private function csvLine(array $fields): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return implode(',', array_map(fn (string|int|null $field): string => (string) $field, $fields));
        }

        fputcsv($handle, $fields, ',', '"', '');
        rewind($handle);
        $line = stream_get_contents($handle);
        fclose($handle);

        return rtrim((string) $line, "\r\n");
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * @throws Exception When the option is not a valid date
     */
    private function dateOption(string $name): ?int
    {
        $value = $this->stringOption($name);
        if ($value === null) {
            return null;
        }

        try {
            return Carbon::parse($value)->getTimestamp();
        } catch (Exception) {
            throw new Exception("Invalid --{$name} date \"{$value}\".");
        }
    }
}
