<?php

declare(strict_types=1);

namespace Grazulex\LaravelChronotrace\Services;

/**
 * Service de nettoyage des données sensibles (PII)
 */
class PIIScrubber
{
    /**
     * Headers that always carry credentials, whatever the configured field list
     */
    private const array SENSITIVE_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-auth-token',
        'x-csrf-token',
        'x-xsrf-token',
    ];

    private const string MASK = '[SCRUBBED]';

    /** @var array<string> */
    private readonly array $scrubFields;

    /** @var array<string> */
    private readonly array $scrubPatterns;

    public function __construct()
    {
        $scrubFields = config('chronotrace.scrub', [
            'password', 'token', 'authorization', 'credit_card', 'ssn', 'email',
        ]);
        $this->scrubFields = is_array($scrubFields) ? $scrubFields : [];

        $scrubPatterns = config('chronotrace.scrub_patterns', [
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/', // emails
            '/\b\d{4}[-\s]?\d{4}[-\s]?\d{4}[-\s]?\d{4}\b/', // cartes de crédit
        ]);
        $this->scrubPatterns = is_array($scrubPatterns) ? $scrubPatterns : [];
    }

    /**
     * Nettoie un tableau de données sensibles
     *
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    public function scrubArray(array $data): array
    {
        if (! config('chronotrace.scrub.enabled', true)) {
            return $data;
        }

        return $this->scrubArrayRecursive($data);
    }

    /**
     * Mask the values of sensitive headers, keeping the shape of the header bag
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $headers
     *
     * @return array<TKey, mixed>
     */
    public function scrubHeaders(array $headers): array
    {
        if (! config('chronotrace.scrub.enabled', true)) {
            return $headers;
        }

        $scrubbed = [];

        foreach ($headers as $name => $value) {
            $lowerName = strtolower((string) $name);

            if (in_array($lowerName, self::SENSITIVE_HEADERS, true) || $this->shouldScrubField($lowerName)) {
                $scrubbed[$name] = is_array($value) ? array_map(fn (): string => self::MASK, $value) : self::MASK;
            } elseif (is_array($value)) {
                $scrubbed[$name] = array_map(fn (mixed $item): mixed => is_string($item) ? $this->scrubString($item) : $item, $value);
            } else {
                $scrubbed[$name] = is_string($value) ? $this->scrubString($value) : $value;
            }
        }

        return $scrubbed;
    }

    /**
     * Mask the sensitive parameters of the query string of a URL
     */
    public function scrubUrl(string $url): string
    {
        if (! config('chronotrace.scrub.enabled', true)) {
            return $url;
        }

        $fragment = '';
        $hashPosition = strpos($url, '#');
        if ($hashPosition !== false) {
            $fragment = substr($url, $hashPosition);
            $url = substr($url, 0, $hashPosition);
        }

        $queryPosition = strpos($url, '?');
        if ($queryPosition !== false) {
            $pairs = explode('&', substr($url, $queryPosition + 1));

            foreach ($pairs as $index => $pair) {
                $parts = explode('=', $pair, 2);
                // "api_token[0]" or "user[password]" => check every segment of the name
                $segments = preg_split('/[\[\]]+/', urldecode($parts[0]), -1, PREG_SPLIT_NO_EMPTY) ?: [];

                foreach ($segments as $segment) {
                    if ($this->shouldScrubField($segment)) {
                        $pairs[$index] = $parts[0] . '=' . self::MASK;

                        break;
                    }
                }
            }

            $url = substr($url, 0, $queryPosition + 1) . implode('&', $pairs);
        }

        return $this->scrubString($url . $fragment);
    }

    /**
     * Mask a response body: key-based masking for JSON documents, patterns otherwise
     */
    public function scrubContent(string $content): string
    {
        if (! config('chronotrace.scrub.enabled', true)) {
            return $content;
        }

        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            $encoded = json_encode($this->scrubArrayRecursive($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if ($encoded !== false) {
                return $encoded;
            }
        }

        return $this->scrubString($content);
    }

    /**
     * Nettoie une chaîne de caractères
     */
    public function scrubString(string $content): string
    {
        if (! config('chronotrace.scrub.enabled', true)) {
            return $content;
        }

        foreach ($this->scrubPatterns as $pattern) {
            if (! is_string($pattern)) {
                continue;
            }

            $result = preg_replace($pattern, self::MASK, $content);
            if ($result !== null) {
                $content = $result;
            }
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    private function scrubArrayRecursive(array $data): array
    {
        $scrubbed = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->shouldScrubField($key)) {
                // Mask the whole value, including arrays (password[]=..., "token": {...})
                $scrubbed[$key] = self::MASK;
            } elseif (is_array($value)) {
                $scrubbed[$key] = $this->scrubArrayRecursive($value);
            } else {
                $scrubbed[$key] = is_string($value) ? $this->scrubString($value) : $value;
            }
        }

        return $scrubbed;
    }

    private function shouldScrubField(string $fieldName): bool
    {
        $lowerFieldName = strtolower($fieldName);

        foreach ($this->scrubFields as $scrubField) {
            if (is_string($scrubField) && str_contains($lowerFieldName, strtolower($scrubField))) {
                return true;
            }
        }

        return false;
    }
}
