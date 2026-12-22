<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

/**
 * HTTP response of one API call.
 */
final class ApiResponse
{
    /**
     * @param array<string, string> $headers lower-cased header names
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /**
     * Value at a dot-separated path of the JSON body, or null if it is not there.
     */
    public function json(string $path = ''): mixed
    {
        $data = json_decode($this->body, true);
        if ($path === '') {
            return $data;
        }
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    public function contentType(): string
    {
        return strtolower(trim(explode(';', $this->headers['content-type'] ?? '')[0]));
    }

    /**
     * Short description for assertion messages.
     */
    public function describe(): string
    {
        return 'HTTP ' . $this->status . ': ' . substr($this->body, 0, 300);
    }
}
