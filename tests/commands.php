<?php

declare(strict_types=1);

use Tianyage\SimpleCache\Cache;

// php -n tests/commands.php，所有命令只记录在内存中。
if (extension_loaded('redis')) {
    fwrite(STDERR, "Run with php -n tests/commands.php\n");
    exit(1);
}

require_once __DIR__ . '/../src/Cache.php';

class RedisException extends RuntimeException {}

class Redis
{
    public const ATOMIC = 0;
    public const OPT_PREFIX = 2;
    public const OPT_SCAN = 4;
    public const SCAN_RETRY = 1;
    public const SCAN_PREFIX = 2;

    public array $pages = [];
    public array $batches = [];
    public int $mode = self::ATOMIC;
    public string $prefix = '';
    public int $scanOptions = 0;
    public array $patterns = [];
    public int $failBatch = 0;

    public function getMode(): int
    {
        return $this->mode;
    }

    public function getOption(int $option): string|int
    {
        return match ($option) {
            self::OPT_PREFIX => $this->prefix,
            self::OPT_SCAN => $this->scanOptions,
        };
    }

    public function scan(&$iterator, string $pattern, int $count): array|false
    {
        if (!$this->pages) {
            throw new RuntimeException('Unexpected SCAN');
        }
        // 模拟 phpredis 的自动前缀，记录实际发给 Redis 的 MATCH 模式。
        $this->patterns[] = ($this->scanOptions & self::SCAN_PREFIX) ? $this->prefix . $pattern : $pattern;
        [$iterator, $keys] = array_shift($this->pages);
        return $keys;
    }

    public function del(array $keys): int|false
    {
        $this->batches[] = $keys;
        return count($this->batches) === $this->failBatch ? false : 0;
    }
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$redis = new Redis();
foreach ([['', 10], ['*', 0]] as [$pattern, $size]) {
    try {
        Cache::delMutil($redis, $pattern, $size);
        throw new RuntimeException('Invalid delete accepted');
    } catch (InvalidArgumentException) {
    }
}

$redis->pages = [[1, []], [2, ['0', '01']], [3, false], ['0', ['01', 'x']]];
check(Cache::redisScan($redis, '*') === ['0', '01', 'x'], 'Wrong scan result');

foreach ([[[0, false]], [[1, ['a']], [1, false]], [[null, false]]] as $pages) {
    $redis->pages = $pages;
    try {
        Cache::delMutil($redis, '*');
        throw new RuntimeException('Ignored SCAN failure');
    } catch (RedisException) {
        check(!$redis->batches, 'Deleted keys after failed SCAN');
    }
}

$redis->pages = [[0, []]];
check(Cache::delMutil($redis, 'absent*') && !$redis->batches, 'Empty match must not send DEL');
check(end($redis->patterns) === 'absent*', 'Pattern changed without a prefix');

foreach ([0, Redis::SCAN_RETRY, Redis::SCAN_PREFIX, Redis::SCAN_PREFIX | Redis::SCAN_RETRY] as $options) {
    $redis = new Redis();
    $redis->prefix = 'user:';
    $redis->scanOptions = $options;
    // 模式与前缀同名时也应按逻辑键匹配，避免误删 user:42。
    $redis->pages = [[1, ['user:user:12']], [0, ['user:user:13']]];
    check(Cache::redisScan($redis, 'user:*') === ['user:user:12', 'user:user:13'], 'Expected full key names');
    $redis->pages = [[0, ['user:user:12']]];
    check(Cache::delMutil($redis, 'user:*'), 'Failed to delete prefixed keys');
    check($redis->patterns === array_fill(0, 3, 'user:user:*'), "Wrong MATCH for scan options $options");
    check($redis->batches === [['user:12']], 'DEL should receive a logical key');
}

$redis = new Redis();
$redis->prefix = 'app:';
$redis->pages = [[0, ['app:a', 'other:b', 'app:b', 'app:c']]];
check(Cache::delMutil($redis, '*', 2), 'A zero DEL count is valid');
check($redis->batches === [['a', 'b'], ['c']], 'Unexpected prefix or batch size');

$redis = new Redis();
$redis->pages = [[0, ['a', 'b', 'c']]];
$redis->failBatch = 2;
check(!Cache::delMutil($redis, '*', 1), 'Ignored failed DEL');
check($redis->batches === [['a'], ['b']], 'Continued after failed DEL');

$redis->mode = 2;
try {
    Cache::redisScan($redis, '*');
    throw new RuntimeException('SCAN accepted in pipeline');
} catch (RedisException) {
}

echo "Command tests passed\n";
