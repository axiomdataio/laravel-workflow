<?php

declare(strict_types=1);

namespace Workflow\Interpreter\Activities;

use Illuminate\Support\Facades\Http;
use Workflow\Activity;

final class HttpActivity extends Activity
{
    public int $timeout = 60;

    public function execute(array $request): mixed
    {
        $method = strtoupper($request['method'] ?? 'GET');
        $url = (string) ($request['url'] ?? '');
        $headers = (array) ($request['headers'] ?? []);
        $options = [];

        if (!empty($headers)) {
            $options['headers'] = $headers;
        }

        if (array_key_exists('timeout', $request)) {
            $options['timeout'] = (int) $request['timeout'];
        }

        if (array_key_exists('body', $request)) {
            $body = $request['body'];
            if (is_array($body)) {
                $options['json'] = $body;
            } else {
                $options['body'] = (string) $body;
            }
        }

        $response = Http::withOptions($options)->send($method, $url);

        return [
            'status' => $response->status(),
            'headers' => $response->headers(),
            'body' => $this->decodeBody($response->body()),
        ];
    }

    private function decodeBody(string $body): mixed
    {
        $trim = ltrim($body);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $decoded = json_decode($body, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }
        return $body;
    }
}

