<?php

declare(strict_types=1);

namespace Workflow\Interpreter\Activities;

use Workflow\Activity;

final class EchoActivity extends Activity
{
    public int $timeout = 0;

    public function execute(mixed $value = null): mixed
    {
        return $value;
    }
}

