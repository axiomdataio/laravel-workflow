<?php

declare(strict_types=1);

namespace Workflow\Interpreter;

use Illuminate\Support\Arr;
use React\Promise\PromiseInterface;
use Workflow\ActivityStub;
use Workflow\ChildWorkflowStub;
use Workflow\SignalMethod;
use Workflow\Workflow;
use function React\Promise\all;

/**
 * GenericWorkflow is an interpreter that executes a JSON DAG definition using the
 * Laravel Workflow engine primitives. It supports a core subset of control and activity nodes.
 */
final class GenericWorkflow extends Workflow
{
    private array $definition;
    private array $nodeById = [];
    private array $edges = [];
    private ExpressionEvaluator $evaluator;
    private NodeRegistry $registry;

    // Signals captured at runtime
    private array $signals = [];

    public function __construct(
        \Workflow\Models\StoredWorkflow $storedWorkflow,
        private readonly string $definitionId,
        private readonly array $inputs = []
    ) {
        parent::__construct($storedWorkflow, $definitionId, $inputs);
        $this->evaluator = new ExpressionEvaluator();
        $this->registry = new NodeRegistry();
    }

    public function execute(): mixed
    {
        $repo = new DefinitionRepository();
        $this->definition = $repo->load($this->definitionId);
        $this->indexDefinition();

        $context = [
            'variables' => $this->definition['variables'] ?? [],
            'inputs' => $this->inputs,
            'node' => [],
            'last' => null,
            'env' => [],
        ];

        $entryNodes = $this->findEntryNodes();
        $ready = $entryNodes;
        $visited = [];

        while (!empty($ready)) {
            $stage = $ready;
            $ready = [];
            $promises = [];
            $stageIds = [];

            foreach ($stage as $nodeId) {
                if (isset($visited[$nodeId])) {
                    continue;
                }
                $node = $this->nodeById[$nodeId] ?? null;
                if (!$node) {
                    throw new \RuntimeException("Unknown node: {$nodeId}");
                }

                $category = $this->categoryOf($node);
                $stageIds[] = $nodeId;
                if ($category === 'activity') {
                    $promises[] = $this->runActivityNode($node, $context);
                } elseif ($node['type'] === 'control.delay') {
                    $promises[] = \Workflow\WorkflowStub::timer((int) $this->param($node, 'seconds', $context, 0));
                } elseif ($node['type'] === 'control.if') {
                    // IF is synchronous: determines routing only
                    $cond = $this->evaluator->evaluateBoolean(Arr::get($node, 'control.switch.0.when', true), $context);
                    $context['node'][$nodeId] = ['condition' => $cond];
                } elseif ($node['type'] === 'control.join') {
                    // Joins are handled in readiness checks; record state for transparency
                    $context['node'][$nodeId] = ['joined' => true];
                } elseif ($node['type'] === 'control.foreach') {
                    $promises[] = $this->runForeachNode($node, $context);
                } elseif ($node['type'] === 'control.wait.signal') {
                    $promises[] = $this->waitForSignal($node, $context);
                } elseif ($node['type'] === 'subworkflow.run') {
                    $promises[] = $this->runSubworkflowNode($node, $context);
                } elseif ($category === 'trigger') {
                    // Entry/trigger nodes produce the initial payload
                    $context['node'][$nodeId] = $this->inputs;
                } else {
                    throw new \RuntimeException("Unsupported node type: {$node['type']}");
                }
            }

            if (!empty($promises)) {
                $results = yield all($promises);
                // Map results back to nodes in order
                $i = 0;
                foreach ($stageIds as $nodeId) {
                    $node = $this->nodeById[$nodeId];
                    $category = $this->categoryOf($node);
                    if (in_array($node['type'], ['control.delay', 'control.foreach', 'control.wait.signal', 'subworkflow.run'], true) || $category === 'activity') {
                        $context['node'][$nodeId] = $results[$i] ?? null;
                        $context['last'] = $context['node'][$nodeId];
                        $i++;
                    }
                }
            }

            foreach ($stage as $nodeId) {
                $visited[$nodeId] = true;
                foreach ($this->outgoing($nodeId) as $edge) {
                    $target = $edge['target'];
                    if ($this->isNodeReady($target, $context)) {
                        $ready[] = $target;
                    }
                }
            }
        }

        return $context['last'];
    }

    #[SignalMethod]
    public function signal(string $name, mixed $payload = null): void
    {
        $this->signals[] = ['name' => $name, 'payload' => $payload];
    }

    private function waitForSignal(array $node, array $context): PromiseInterface
    {
        $names = Arr::get($node, 'params.signals', []);
        $timeout = (int) ($this->param($node, 'timeoutSeconds', $context, 0));
        $onTimeout = Arr::get($node, 'params.onTimeout');

        return \Workflow\WorkflowStub::await(function () use (&$names): bool {
            return !empty($this->signals) && (empty($names) || in_array($this->signals[0]['name'], $names, true));
        })->then(function () use (&$names, $onTimeout, $timeout) {
            if (empty($this->signals)) {
                return ['signal' => $onTimeout, 'payload' => null, 'timeout' => $timeout];
            }
            $sig = array_shift($this->signals);
            return ['signal' => $sig['name'], 'payload' => $sig['payload']];
        });
    }

    private function runActivityNode(array $node, array $context): PromiseInterface
    {
        $type = $node['type'];
        $descriptor = $this->registry->get($type);
        if (!$descriptor || empty($descriptor['implementation'])) {
            throw new \RuntimeException("No implementation for node type {$type}");
        }

        $params = $this->evaluator->evaluate($node['params'] ?? [], $context);
        /** @var class-string $activityClass */
        $activityClass = $descriptor['implementation'];
        return ActivityStub::make($activityClass, $params);
    }

    private function runSubworkflowNode(array $node, array $context): PromiseInterface
    {
        $inputs = $this->evaluator->evaluate(Arr::get($node, 'subworkflow.inputs', []), $context);
        $workflowId = (string) Arr::get($node, 'subworkflow.workflowId');
        return ChildWorkflowStub::make(\Workflow\Interpreter\GenericWorkflow::class, $workflowId, $inputs);
    }

    private function runForeachNode(array $node, array $context): PromiseInterface
    {
        $of = $this->evaluator->evaluate(Arr::get($node, 'control.foreachOf'), $context);
        $concurrency = (int) (Arr::get($node, 'control.concurrency', 10));
        $nextEdgeTargets = array_map(static fn ($e) => $e['target'], $this->outgoing($node['id']));
        if (count($nextEdgeTargets) !== 1) {
            throw new \RuntimeException('Foreach node must have exactly one outgoing edge to the inner node.');
        }
        $innerNodeId = $nextEdgeTargets[0];

        $promises = [];
        $index = 0;
        foreach ((array) $of as $item) {
            $subflowInputs = [ 'item' => $item, 'index' => $index++ ] + $context;
            $promises[] = ChildWorkflowStub::make(\Workflow\Interpreter\GenericWorkflow::class, $this->definitionId, $subflowInputs);
        }
        return all($promises);
    }

    private function isNodeReady(string $nodeId, array $context): bool
    {
        $incoming = $this->incoming($nodeId);
        if (empty($incoming)) {
            return true;
        }

        $node = $this->nodeById[$nodeId];
        if ($node['type'] === 'control.join') {
            $mode = Arr::get($node, 'control.join', 'all');
            if ($mode === 'any') {
                foreach ($incoming as $edge) {
                    if (array_key_exists($edge['source'], $context['node'])) {
                        return true;
                    }
                }
                return false;
            }
            foreach ($incoming as $edge) {
                if (!array_key_exists($edge['source'], $context['node'])) {
                    return false;
                }
            }
            return true;
        }

        foreach ($incoming as $edge) {
            if (!$this->edgePasses($edge, $context)) {
                continue;
            }
            if (!array_key_exists($edge['source'], $context['node'])) {
                return false;
            }
        }
        return true;
    }

    private function edgePasses(array $edge, array $context): bool
    {
        $expr = $edge['condition'] ?? null;
        if ($expr === null) {
            return true;
        }
        return $this->evaluator->evaluateBoolean($expr, $context);
    }

    private function outgoing(string $nodeId): array
    {
        return array_values(array_filter($this->edges, static fn ($e) => $e['source'] === $nodeId));
    }

    private function incoming(string $nodeId): array
    {
        return array_values(array_filter($this->edges, static fn ($e) => $e['target'] === $nodeId));
    }

    private function indexDefinition(): void
    {
        $this->nodeById = [];
        foreach (($this->definition['nodes'] ?? []) as $node) {
            $this->nodeById[$node['id']] = $node;
        }
        $this->edges = $this->definition['edges'] ?? [];
    }

    private function findEntryNodes(): array
    {
        $hasIncoming = [];
        foreach ($this->edges as $edge) {
            $hasIncoming[$edge['target']] = true;
        }
        $entries = [];
        foreach ($this->nodeById as $id => $node) {
            if (!isset($hasIncoming[$id]) || $this->categoryOf($node) === 'trigger') {
                $entries[] = $id;
            }
        }
        return $entries;
    }

    private function categoryOf(array $node): string
    {
        $descriptor = $this->registry->get($node['type']) ?? [];
        return $descriptor['category'] ?? ($node['category'] ?? 'activity');
    }
}

