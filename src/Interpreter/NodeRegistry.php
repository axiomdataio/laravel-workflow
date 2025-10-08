<?php

declare(strict_types=1);

namespace Workflow\Interpreter;

/**
 * NodeRegistry maintains a mapping from node type keys to implementation metadata.
 * Activity nodes map to an Activity class. Control nodes are handled by the interpreter,
 * but we keep descriptors for validation and defaults.
 */
final class NodeRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $descriptors = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    public function register(string $type, array $descriptor): void
    {
        $this->descriptors[$type] = $descriptor;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $type): ?array
    {
        return $this->descriptors[$type] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->descriptors;
    }

    private function registerDefaults(): void
    {
        // Control nodes (handled internally by the interpreter)
        $this->register('trigger.webhook', [ 'category' => 'trigger' ]);
        $this->register('control.if', [ 'category' => 'control' ]);
        $this->register('control.join', [ 'category' => 'control' ]);
        $this->register('control.foreach', [ 'category' => 'control' ]);
        $this->register('control.delay', [ 'category' => 'control' ]);
        $this->register('control.wait.signal', [ 'category' => 'control' ]);
        $this->register('control.return', [ 'category' => 'control' ]);
        $this->register('subworkflow.run', [ 'category' => 'activity', 'implementation' => null ]);

        // Activity nodes (map to Activity classes)
        $this->register('activity.echo', [
            'category' => 'activity',
            'implementation' => \Workflow\Interpreter\Activities\EchoActivity::class,
        ]);

        $this->register('activity.httpRequest', [
            'category' => 'activity',
            'implementation' => \Workflow\Interpreter\Activities\HttpActivity::class,
        ]);
    }
}

