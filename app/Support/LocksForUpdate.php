<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

trait LocksForUpdate
{
    public function lockAndApply($resource, $fn)
    {
        Cache::lock($this->lockKey($resource), 10)->block(5, function () use ($resource, $fn) {
            $fn($resource);
        });
    }
}
