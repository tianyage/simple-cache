<?php

declare(strict_types=1);

namespace Tianyage\SimpleCache;

use ErrorException;
use Exception;
use Redis;
use RedisException;
use Throwable;

class Cache
{
    private static array $instances     = [];
    private static array $lastCheckTime = []; // 记录最后一次检查时间
    private static array $configs       = [];
    
    private const DEFAULT_STORE = 'default';
    private const PING_INTERVAL = 5;
    
    /**
     * 获取 Redis 单例
     *
     * @param int    $index 数据库编号
     * @param string $store 配置名称
     *
     * @return Redis
     */
    public static function getInstance(int $index, string $store = self::DEFAULT_STORE): Redis
    {
        if (!isset(self::$instances[$store][$index])) {
            return self::createInstance($index, $store);
        }
        
        $redis       = self::$instances[$store][$index];
        $lastChecked = self::$lastCheckTime[$store][$index] ?? 0;
        // 调用方持有原生对象，可能自行 close() 或 select()。
        if (self::getDbNum($redis) !== (string)$index) {
            return self::reconnect($index, $store);
        }
        if (time() - $lastChecked < self::PING_INTERVAL) {
            return $redis;
        }
        
        try {
            // 在事务或管道中 PING 会被排队，改变调用方 exec() 的返回值。
            if ($redis->getMode() !== Redis::ATOMIC) {
                return $redis;
            }
            $pong = $redis->ping();
        } catch (RedisException|ErrorException) {
            // Webman 会将 socket 写入警告转换为 ErrorException。
            $pong = false;
        }
        
        if ($pong === false) {
            return self::reconnect($index, $store);
        }
        self::$lastCheckTime[$store][$index] = time();
        return $redis;
    }
    
    /**
     * 创建新的 Redis 实例
     *
     * @param int    $index
     * @param string $store
     *
     * @return Redis
     */
    private static function createInstance(int $index, string $store): Redis
    {
        $config = self::loadConfig($store);
        
        $hostname = $config['hostname'] ?? '127.0.0.1';
        if (!is_string($hostname) || trim($hostname) === '') {
            throw new RedisException("Redis配置'{$store}'的主机地址无效");
        }
        
        $port = $config['port'] ?? 6379;
        if (is_string($port) && preg_match('/^[0-9]+$/D', $port)) {
            $port = (int)$port;
        }
        // 端口 0 可用于 Unix socket。
        if (!is_int($port) || $port < 0 || $port > 65535) {
            throw new RedisException("Redis配置'{$store}'的端口无效");
        }
        
        // 超时单位为秒，支持小数和环境变量中的数字字符串。旧配置沿用 5 秒连接超时和默认读取行为。
        foreach (
            [
                'timeout'      => 5.0,
                'read_timeout' => 0.0,
            ] as $key => $default
        ) {
            $value = $config[$key] ?? $default;
            
            if (!is_numeric($value)) {
                throw new RedisException("Redis配置'{$store}'的 {$key} 必须是数值");
            }
            
            $value = (float)$value;
            
            if (!is_finite($value) || $value < 0) {
                throw new RedisException("Redis配置'{$store}'的 {$key} 必须是非负有限数值");
            }
            
            $config[$key] = $value;
        }
        
        try {
            $redis     = new CacheConnection();
            $connected = $redis->connect(
                $hostname,
                $port,
                $config['timeout'],     // 建立连接的超时时间（秒）
                null,
                300,                    // 重试间隔（毫秒）
                $config['read_timeout'] // 等待 Redis 响应的超时时间（秒）
            );
            
            if (!$connected) {
                throw new RedisException('connect() 返回 false');
            }
            $password = $config['password'] ?? '';
            if (is_int($password)) {
                $password = (string)$password;
            }
            if (!in_array(
                    $password,
                    [
                        '',
                        false,
                        [],
                    ],
                    true
                ) && !$redis->auth($password)) {
                throw new RedisException('Redis 认证失败');
            }
            if (!$redis->select($index)) {
                throw new RedisException("选择 Redis 数据库 {$index} 失败");
            }
            self::$instances[$store][$index]     = $redis;
            self::$lastCheckTime[$store][$index] = time();
            
            return $redis;
        } catch (Exception $e) {
            throw new RedisException("连接 Redis 失败: " . $e->getMessage(), 0, $e);
        }
    }
    
    /**
     * 重连 Redis 实例
     *
     * @param int    $index
     * @param string $store
     *
     * @return Redis
     */
    private static function reconnect(int $index, string $store): Redis
    {
        unset(self::$instances[$store][$index], self::$lastCheckTime[$store][$index]);
        
        try {
            return self::createInstance($index, $store);
        } catch (Exception $e) {
            throw new RedisException("Redis 重连失败: " . $e->getMessage(), 0, $e);
        }
    }
    
    /**
     * 加载配置
     *
     * @param string $store
     *
     * @return array
     */
    private static function loadConfig(string $store = self::DEFAULT_STORE): array
    {
        if (self::$configs === []) {
            $configPath = self::resolveConfigPath();
            try {
                self::$configs = require $configPath;
            } catch (Throwable $e) {
                throw new RedisException("加载Redis配置失败({$configPath}): " . $e->getMessage(), 0, $e);
            }
        }
        
        $config = self::$configs[$store] ?? null;
        if (!is_array($config) || $config === []) {
            throw new RedisException("Redis配置'{$store}'不存在或格式错误");
        }
        return $config;
    }
    
    /**
     * 解析配置路径
     *
     * @return string
     */
    private static function resolveConfigPath(): string
    {
        if (function_exists('root_path')) {
            $root_path = root_path();
            // 保证目录结尾带有斜杠
            $root_path = rtrim($root_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            return $root_path . 'config' . DIRECTORY_SEPARATOR . 'simple-cache.php';
        }
        
        $vendorDir   = realpath(dirname(__DIR__));
        $projectRoot = dirname($vendorDir, 3);
        $configPath  = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'simple-cache.php';
        
        if (file_exists($configPath)) {
            return $configPath;
        }
        throw new RedisException("Redis配置文件不存在: {$configPath}");
    }
    
    /**
     * 获取某项配置
     */
    public static function config(string $key = '', mixed $default = '', string $store = self::DEFAULT_STORE): mixed
    {
        $config = self::loadConfig($store);
        if ($key === '') {
            return $config;
        }
        
        foreach (explode('.', $key) as $part) {
            if (!is_array($config) || !array_key_exists($part, $config)) {
                return $default;
            }
            $config = $config[$part];
        }
        return $config ?? $default;
    }
    
    
    /**
     * 按逻辑键名扫描，返回包含前缀的完整键名。未设置前缀时原样使用匹配模式。
     *
     * @param Redis  $redis
     * @param string $pattern 要匹配的规则  'test_*'
     * @param int    $count   每次遍历数量 count越大总耗时越短，但单次阻塞越长。 建议5000-10000。并发不高则可以调至接近1w。
     * @param int    $timeout
     *
     * @return array
     */
    public static function redisScan(Redis $redis, string $pattern, int $count = 5000, int $timeout = 30): array
    {
        if ($count <= 0 || $timeout <= 0) {
            throw new \InvalidArgumentException('count 和 timeout 必须大于 0');
        }
        if ($redis->getMode() !== Redis::ATOMIC) {
            throw new RedisException('不能在事务或管道中执行 SCAN');
        }
        
        // 只读取调用方的选项。SCAN_PREFIX 可与 SCAN_RETRY 同时开启，此时由扩展添加前缀。
        $prefix = (string)$redis->getOption(Redis::OPT_PREFIX);
        if ($prefix !== '') {
            $autoPrefix = defined('Redis::SCAN_PREFIX') && ($redis->getOption(Redis::OPT_SCAN) & Redis::SCAN_PREFIX);
            if (!$autoPrefix) {
                // 前缀是固定字符串，只有调用方传入的模式参与通配符匹配。
                $pattern = addcslashes($prefix, '\\*?[]') . $pattern;
            }
        }

        $keys     = [];
        $iterator = null;
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        do {
            $previous = $iterator;
            $data     = $redis->scan($iterator, $pattern, $count);
            if (hrtime(true) > $deadline) {
                throw new RedisException("redisScan超时{$timeout}秒");
            }
            if ($data === false && $previous === null && (string)$iterator === '0') {
                throw new RedisException('Redis SCAN 执行失败');
            }
            // 空页并不代表遍历结束，但非零游标停滞会造成重复请求。
            if ($iterator === null || ($previous !== null && (string)$previous === (string)$iterator)) {
                throw new RedisException('Redis SCAN 游标未推进');
            }
            foreach ($data ?: [] as $key) {
                if ($prefix !== '' && !str_starts_with($key, $prefix)) {
                    continue;
                }
                $keys[$key] = $key;
            }
        } while ($iterator !== 0 && $iterator !== '0');
        
        return array_values($keys);
    }
    
    /**
     * 使用与 redisScan() 相同的逻辑键名模式。先扫描完成，避免扫描超时导致部分删除。
     * 某一批执行失败时返回 false，已删除的批次不会回滚。
     */
    public static function delMutil(Redis $redis, string $key, int $batchSize = 1000): bool
    {
        if ($key === '') {
            throw new \InvalidArgumentException('删除模式不能为空');
        }
        if ($batchSize <= 0) {
            throw new \InvalidArgumentException('batchSize 必须大于 0');
        }
        
        $keys = self::redisScan($redis, $key);
        $prefixLength = strlen((string)$redis->getOption(Redis::OPT_PREFIX));
        $batch = [];
        foreach ($keys as $name) {
            // redisScan() 返回完整键名，DEL 会自动加前缀，因此只去掉开头的一份前缀。
            $batch[] = $prefixLength > 0 ? substr($name, $prefixLength) : $name;
            if (count($batch) === $batchSize) {
                if ($redis->del($batch) === false) {
                    return false;
                }
                $batch = [];
            }
        }
        return $batch === [] || $redis->del($batch) !== false;
    }
    
    /**
     * 返回实例信息，配置中的 password 已脱敏，instances 仍包含原生连接对象。
     *
     * @return array
     */
    public static function queryInstance(): array
    {
        $configs = self::$configs;
        foreach ($configs as $name => $config) {
            if (isset($config['password'])) {
                $configs[$name]['password'] = '******';
            }
        }
        
        $checkDb = [];
        foreach (self::$instances as $store => $instances) {
            foreach ($instances as $index => $instance) {
                $checkDb[$store][$index] = self::getDbNum($instance);
            }
        }
        return [
            'date'          => date("Y-m-d H:i:s"),
            'instances'     => self::$instances,
            'configs'       => $configs,
            'lastCheckTime' => self::$lastCheckTime,
            'checkDb'       => $checkDb,
        ];
    }
    
    /**
     * 获取当前连接的数据库编号
     *
     * @param Redis $redis
     *
     * @return string|null
     */
    public static function getDbNum(Redis $redis): ?string
    {
        if ($redis instanceof CacheConnection && $redis->wasClosed()) {
            return null;
        }
        
        // 使用客户端记录的库编号，避免依赖 CLIENT INFO 的版本和权限。
        try {
            $index = $redis->isConnected() ? $redis->getDBNum() : false;
            return $index === false ? null : (string)$index;
        } catch (RedisException|ErrorException) {
            return null;
        }
    }
}