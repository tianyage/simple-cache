<?php

declare(strict_types=1);

namespace Tianyage\SimpleCache;

use Redis;

/** @internal */
final class CacheConnection extends Redis
{
    private bool $closed = false;

    public function close(): bool
    {
        // 部分 phpredis 版本在 close() 后查询连接状态就会重连，但不会重新选库。
        $this->closed = true;
        return parent::close();
    }

    public function wasClosed(): bool
    {
        return $this->closed;
    }
}
