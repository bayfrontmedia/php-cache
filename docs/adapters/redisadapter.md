# [PHP-Cache](../README.md) > Adapters > RedisAdapter

- Storage location: Redis
- Description: PSR-6 Redis pool

Due to the advanced features of the `RedisAdapter`, additional Redis keys are created for pool items
used to store metadata and tag sets.

Example:

```php
$redis = new Redis();

try {
    $redis->pconnect('10.0.0.1', 6379, 2, 'cache');
} catch (RedisException $e) {
    $redis->connect('10.0.0.1', 6379, 2);
}

$redis->auth([
    'USERNAME',
    'PASSWORD'
]);

$config = [
    'prefix' => '', // Key prefix automatically applied to all items within the Redis database
    'tags' => [], // Unremovable tags automatically added to all items
    'compression' => CacheUtilities::COMPRESSION_METHOD_GZIP, // Compression method
    'compression_min_bytes' => 1024, // Minimum item size required before applying compression
    'serialization' => CacheUtilities::SERIALIZATION_METHOD_PHP, // Serialization method
    'lock_ttl' => 30, // Default lock TTL, in seconds
    'allowed_classes' => true // Classes allowed when unserializing items using PHP serialization
];

$pool = new RedisAdapter($redis, $config);
```

The `$config` array shown above represents the default values which will automatically be set if not defined.
[CacheUtilities constants](../README.md#constants) should be used for the `compression` and `serialization` values.

The `RedisAdapter` constructor will throw a `Bayfront\Cache\Exceptions\CacheException`
if there is an error with the configuration array.

### Prefix

A unique, non-empty `prefix` is recommended, especially when the Redis database is shared.
The `clear` method removes all keys within the pool's prefix.

### Allowed classes

The `allowed_classes` value is passed to PHP's `unserialize` function when items are saved using
`CacheUtilities::SERIALIZATION_METHOD_PHP`. It can be `true` (all classes), `false` (no classes),
or an array of allowed class names. Disallowed objects are returned as `__PHP_Incomplete_Class`.

If untrusted parties may be able to write to the Redis database, setting `allowed_classes` to `false`
or a list of trusted classes is strongly recommended to prevent PHP object injection.
This option does not apply to igbinary serialization.

### Redis requirements

- The `Redis` instance should not use the `Redis::OPT_SERIALIZER`, `Redis::OPT_PREFIX` or `Redis::OPT_COMPRESSION` options,
  as the adapter handles prefixing, serialization and compression itself.
- Lua scripts access keys which are not passed as script keys, so Redis Cluster is not supported.
- Methods which communicate with Redis may throw a `RedisException` if a connection error occurs.

## Methods

For a list of methods included with the `RedisAdapter`, see [CacheItemPoolInterface](../interfaces/cacheitempoolinterface.md).