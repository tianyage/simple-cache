<?php

declare(strict_types=1);

use Tianyage\SimpleCache\Cache;

// php -n tests/reconnect.php，不加载扩展，也不访问实际 Redis。
if (extension_loaded('redis')) {
    fwrite(STDERR, "Run with php -n tests/reconnect.php\n");
    exit(1);
}

require_once __DIR__ . '/../src/Cache.php';

class RedisException extends RuntimeException {}

class Redis
{
    public const ATOMIC = 0;
    public const PIPELINE = 2;
    public static string $failAt = '';
    public int $mode = self::ATOMIC;
    public ?string $password = null;
    public string $pingResult = 'ok';
    public int $pings = 0;
    public int $db;
    public int $port;
    public float $timeout;
    public float $readTimeout;

    public function close(): bool
    {
        // 模拟扩展在 close 后调用 isConnected() 仍返回 true。
        return true;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function getDBNum(): int
    {
        return $this->db;
    }

    public function getMode(): int
    {
        return $this->mode;
    }

    public function connect(
        string $hostname,
        int $port,
        float $timeout,
        ?string $persistentId,
        int $retryInterval,
        float $readTimeout
    ): bool {
        $this->port = $port;
        $this->timeout = $timeout;
        $this->readTimeout = $readTimeout;
        return self::$failAt !== 'connect';
    }

    public function auth(string $password): bool
    {
        $this->password = $password;
        return self::$failAt !== 'auth';
    }

    public function select(int $index): bool
    {
        $this->db = $index;
        return self::$failAt !== 'select';
    }

    public function ping(): bool
    {
        ++$this->pings;
        return match ($this->pingResult) {
            'warning' => trigger_error('Redis::ping(): Broken pipe', E_USER_WARNING),
            'exception' => throw new RedisException('Connection lost'),
            'false' => false,
            default => true,
        };
    }
}

require_once __DIR__ . '/../src/CacheConnection.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// 模拟 Webman 将 PHP 警告转换为 ErrorException。
set_error_handler(static function (int $level, string $message): void {
    throw new ErrorException($message, 0, $level);
});

$configs = new ReflectionProperty(Cache::class, 'configs');
$lastCheck = new ReflectionProperty(Cache::class, 'lastCheckTime');
if (PHP_VERSION_ID < 80100) {
    $configs->setAccessible(true);
    $lastCheck->setAccessible(true);
}
$configs->setValue(null, [
    'test' => ['password' => 'test', 'port' => '6380', 'timeout' => '1.5', 'read_timeout' => 0.25],
    'queue' => ['read_timeout' => '35'],
    'bad_timeout' => ['timeout' => -1],
    'bad_read_timeout' => ['read_timeout' => 'invalid'],
    'invalid' => ['port' => 'invalid'],
    'default' => ['password' => '0', 'port' => 6379, 'options' => ['enabled' => false]],
]);
// 旧配置沿用原来的超时，单独配置读取超时不影响连接超时。
$default = Cache::getInstance(3);
check($default->timeout === 5.0 && $default->readTimeout === 0.0, 'Legacy timeout defaults changed');
$queue = Cache::getInstance(3, 'queue');
check($queue->timeout === 5.0 && $queue->readTimeout === 35.0, 'Queue timeout settings ignored');
foreach (['bad_timeout', 'bad_read_timeout'] as $store) {
    try {
        Cache::getInstance(3, $store);
        throw new RuntimeException("Invalid timeout accepted for $store");
    } catch (RedisException $e) {
        check(str_contains($e->getMessage(), $store), 'Missing store in timeout error');
    }
}

$redis = Cache::getInstance(3, 'test');
check($redis->timeout === 1.5 && $redis->readTimeout === 0.25, 'Fractional timeouts ignored');
$lastCheck->setValue(null, []);
check(Cache::getInstance(3, 'test') === $redis && $redis->pings === 1, 'Healthy connection replaced');
check(Cache::getInstance(3, 'test') === $redis && $redis->pings === 1, 'Unexpected second ping');

foreach (['warning', 'exception', 'false'] as $result) {
    $lastCheck->setValue(null, []);
    $redis->pingResult = $result;
    $new = Cache::getInstance(3, 'test');
    check($new !== $redis && $new->db === 3, "Failed to reconnect on $result");
    check($new->timeout === 1.5 && $new->readTimeout === 0.25, 'Reconnect lost timeout settings');
    check(Cache::getInstance(3, 'test') === $new && $new->pings === 0, 'New connection not reused');
    $redis = $new;
}

foreach (['connect', 'auth', 'select'] as $step) {
    $lastCheck->setValue(null, []);
    $redis->pingResult = 'exception';
    Redis::$failAt = $step;
    try {
        Cache::getInstance(3, 'test');
        throw new RuntimeException("Ignored $step failure");
    } catch (RedisException $e) {
        check(!isset($lastCheck->getValue()['test'][3]), "Recorded a successful check after $step failure");
    }
    Redis::$failAt = '';
    $new = Cache::getInstance(3, 'test');
    check($new !== $redis && $new->db === 3, "Failed to recover after $step failure");
    $redis = $new;
}

check($redis->port === 6380, 'Numeric string port not converted');
try {
    Cache::getInstance(3, 'invalid');
    throw new RuntimeException('Invalid port accepted');
} catch (RedisException) {
}
check(Cache::config('port') === 6379, 'Port must be an integer');
check(Cache::config('options.enabled') === false, 'Boolean config changed');
check(Cache::config('missing', 42) === 42, 'Numeric default changed');

$other = Cache::getInstance(3);
check($other !== $redis && $other->password === '0', 'Store isolation or authentication failed');
$other->select(4);
$correct = Cache::getInstance(3);
check($correct->db === 3 && $other->db === 4, 'Reused the wrong database');
$correct->close();
check(Cache::getDbNum($correct) === null, 'Reported a closed connection');
check(Cache::getInstance(3) !== $correct, 'Returned a closed connection');

$lastCheck->setValue(null, []);
$redis->mode = Redis::PIPELINE;
check(Cache::getInstance(3, 'test') === $redis && $redis->pings === 0, 'Ping queued inside pipeline');
$redis->mode = Redis::ATOMIC;
check(Cache::getInstance(3, 'test')->pings === 1, 'Skipped ping after pipeline');
$info = Cache::queryInstance();
check($info['checkDb']['test'][3] === '3', 'Wrong database reported');
check($info['configs']['test']['password'] === '******', 'Password exposed in diagnostics');
check(Cache::config('password', '', 'test') === 'test', 'Diagnostics changed credentials');

restore_error_handler();
echo "Reconnect tests passed\n";
