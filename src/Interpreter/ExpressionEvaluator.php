<?php

declare(strict_types=1);

namespace Workflow\Interpreter;

/**
 * A minimal, deterministic expression evaluator used by the interpreter to resolve node params and conditions.
 *
 * Supported forms:
 * - String interpolation using {{ path.to.value }} placeholders with dot-notation.
 * - Plain literals (null, bool, number, string, arrays, objects) are passed through unchanged.
 * - Objects of shape [ 'expr' => string ] are treated as expressions and evaluated against the context root.
 *
 * Context root contains keys:
 * - variables: workflow-level variables
 * - inputs: trigger payload when starting the workflow
 * - node: map of nodeId => last output value produced by that node
 * - last: alias to the last produced output (when sequential)
 * - env: getenv values (read-only snapshot)
 */
final class ExpressionEvaluator
{
    public function __construct(
        private readonly array $envSnapshot = []
    ) {
    }

    public function evaluate(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            if (array_key_exists('expr', $value) && is_string($value['expr'])) {
                return $this->evaluateString($value['expr'], $context);
            }
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->evaluate($item, $context);
            }
            return $result;
        }

        if (is_string($value)) {
            return $this->evaluateString($value, $context);
        }

        return $value;
    }

    public function evaluateBoolean(mixed $value, array $context): bool
    {
        $result = $this->evaluate($value, $context);
        if (is_bool($result)) {
            return $result;
        }
        if (is_numeric($result)) {
            return (float) $result !== 0.0;
        }
        if (is_string($result)) {
            $lower = strtolower(trim($result));
            if ($lower === 'true') {
                return true;
            }
            if ($lower === 'false') {
                return false;
            }
            return $lower !== '';
        }
        return ! empty($result);
    }

    private function evaluateString(string $template, array $context): mixed
    {
        // If string is exactly a single interpolation like "{{ a.b }}", return the resolved value type, not string
        if (preg_match('/^\s*\{\{\s*(.*?)\s*\}\}\s*$/', $template, $m) === 1) {
            return $this->resolvePath($m[1], $context);
        }

        // Otherwise, perform interpolation for any occurrences and return resulting string
        $out = preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/', function ($matches) use ($context) {
            $resolved = $this->resolvePath($matches[1], $context);
            if (is_scalar($resolved) || $resolved === null) {
                return (string) ($resolved ?? '');
            }
            return json_encode($resolved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $template);

        return $out;
    }

    private function resolvePath(string $path, array $context): mixed
    {
        $parts = array_values(array_filter(array_map(static fn ($p) => trim($p), explode('.', $path)), static fn ($p) => $p !== ''));
        if (count($parts) === 0) {
            return null;
        }

        $rootKey = array_shift($parts);
        $root = match ($rootKey) {
            'variables' => $context['variables'] ?? [],
            'inputs' => $context['inputs'] ?? [],
            'node' => $context['node'] ?? [],
            'last' => $context['last'] ?? null,
            'env' => $this->envSnapshot ?: $this->snapshotEnv(),
            default => ($context[$rootKey] ?? null),
        };

        $current = $root;
        foreach ($parts as $segment) {
            if (is_array($current)) {
                if (array_key_exists($segment, $current)) {
                    $current = $current[$segment];
                } else {
                    // support numeric segment for arrays
                    if (ctype_digit($segment)) {
                        $index = (int) $segment;
                        $current = $current[$index] ?? null;
                    } else {
                        return null;
                    }
                }
            } elseif (is_object($current)) {
                $current = $current->{$segment} ?? null;
            } else {
                return null;
            }
        }

        return $current;
    }

    private function snapshotEnv(): array
    {
        $vars = [];
        foreach ($_ENV as $k => $v) {
            $vars[$k] = $v;
        }
        foreach ($_SERVER as $k => $v) {
            if (!array_key_exists($k, $vars) && is_string($v)) {
                $vars[$k] = $v;
            }
        }
        return $vars;
    }
}

