<?php

declare(strict_types=1);

namespace Workflow\Interpreter;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

final class DefinitionRepository
{
    public function __construct(
        private readonly ?Filesystem $disk = null,
        private readonly string $basePath = 'workflows'
    ) {
    }

    /**
     * Load a workflow definition JSON by id or name.
     * Files are expected under $basePath as "$id.json".
     *
     * @return array<string, mixed>
     */
    public function load(string $id): array
    {
        $disk = $this->disk ?? Storage::disk(config('filesystems.default'));
        $path = rtrim($this->basePath, '/')."/{$id}.json";
        if (!$disk->exists($path)) {
            throw new \RuntimeException("Workflow definition not found: {$path}");
        }
        $json = $disk->get($path);
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException("Invalid workflow JSON for {$id}");
        }
        return $data;
    }
}

