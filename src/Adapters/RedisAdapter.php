<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

/** @noinspection PhpUnused */

namespace Bayfront\Cache\Adapters;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\Cache\Exceptions\CacheException;
use Bayfront\Cache\Exceptions\InvalidArgumentException;
use Bayfront\Cache\Interfaces\CacheItemInterface as BayfrontCacheItemInterface;
use Bayfront\Cache\Interfaces\CacheItemPoolInterface;
use Bayfront\Cache\Items\RedisCacheItem;
use Bayfront\Cache\Utilities\CacheUtilities;
use Bayfront\StringHelpers\Str;
use Psr\Cache\CacheItemInterface;
use Redis;
use RedisException;
use Stringable;
use TypeError;

class RedisAdapter extends CacheUtilities implements CacheItemPoolInterface
{

    private Redis $redis;

    /** @var array<string, mixed> */
    private array $config;

    // Prefixed key namespaces, resolved once from the configuration

    private string $item_prefix;
    private string $lock_prefix;
    private string $meta_prefix;
    private string $tag_prefix;

    /** @var array<int, string> */
    private array $config_tags;
    private string $compression;
    private int $compression_min_bytes;
    private string $serialization;
    private int $lock_ttl;

    /** @var bool|array<int, string> */
    private bool|array $allowed_classes;

    /**
     * @param Redis $redis
     * @param array<string, mixed> $config
     * @throws CacheException
     */
    public function __construct(Redis $redis, array $config = [])
    {
        $this->redis = $redis;
        $this->config = Arr::only(array_merge([
            'prefix' => '', // Key prefix automatically applied to all items within the Redis database
            'tags' => [], // Unremovable tags automatically added to all items
            'compression' => self::COMPRESSION_METHOD_GZIP, // Compression method
            'compression_min_bytes' => 1024, // Minimum item size required before applying compression
            'serialization' => self::SERIALIZATION_METHOD_PHP, // Serialization method
            'lock_ttl' => 30, // Default lock TTL, in seconds
            'allowed_classes' => true // Classes allowed when unserializing items using PHP serialization
        ], $config), [
            'prefix',
            'tags',
            'compression',
            'compression_min_bytes',
            'serialization',
            'lock_ttl',
            'allowed_classes'
        ]);

        $this->compression = $this->validatedMethodConfig('compression');
        $this->serialization = $this->validatedMethodConfig('serialization');

        $prefix = $this->config['prefix'];
        $prefix = is_scalar($prefix) || $prefix instanceof Stringable ? (string)$prefix : '';

        $this->item_prefix = $prefix . 'item|';
        $this->lock_prefix = $prefix . 'lock|';
        $this->meta_prefix = $prefix . 'meta|';
        $this->tag_prefix = $prefix . 'tag|';

        $this->config_tags = is_array($this->config['tags']) ? $this->normalizeTags($this->config['tags']) : [];
        $this->compression_min_bytes = is_numeric($this->config['compression_min_bytes']) ? (int)$this->config['compression_min_bytes'] : 1024;
        $this->lock_ttl = is_numeric($this->config['lock_ttl']) ? (int)$this->config['lock_ttl'] : 30;

        $allowed_classes = $this->config['allowed_classes'];

        if (is_array($allowed_classes)) {
            $this->allowed_classes = array_values(array_filter($allowed_classes, 'is_string'));
        } else {
            $this->allowed_classes = !is_bool($allowed_classes) || $allowed_classes;
        }

    }

    /**
     * Get validated compression or serialization method from the configuration array.
     *
     * @param string $type (compression or serialization)
     * @return string
     * @throws CacheException
     */
    private function validatedMethodConfig(string $type): string
    {

        $method = $this->config[$type];

        if (!is_scalar($method) && !$method instanceof Stringable) { // Consistent with passing a non-string value to a string parameter
            throw new TypeError('Invalid ' . $type . ' method: must be of type string, ' . get_debug_type($method) . ' given');
        }

        $method = (string)$method;

        $valid = $type === 'compression' ? self::isValidCompressionMethod($method) : self::isValidSerializationMethod($method);

        if (!$valid) {
            throw new CacheException('Unable to instantiate RedisAdapter: Invalid ' . $type . ' method (' . $method . ')');
        }

        return $method;

    }

    /**
     * Normalize tags to a list of unique strings.
     *
     * @param array<mixed> $tags
     * @return array<int, string>
     */
    private function normalizeTags(array $tags): array
    {

        $return = [];

        foreach ($tags as $tag) {
            if (is_scalar($tag) || $tag instanceof Stringable) {
                $return[] = (string)$tag;
            }
        }

        return array_values(array_unique($return));

    }

    /**
     * Escape glob-style pattern characters used by SCAN.
     *
     * @param string $string
     * @return string
     */
    private function escapePattern(string $string): string
    {
        return addcslashes($string, '\\*?[]^');
    }

    /**
     * Get prefixed item key.
     *
     * @param string $key
     * @return string
     */
    private function getPrefixedItemKey(string $key): string
    {
        return $this->item_prefix . $key;
    }

    /**
     * Get prefixed lock key.
     *
     * @param string $key
     * @return string
     */
    private function getPrefixedLockKey(string $key): string
    {
        return $this->lock_prefix . $key;
    }

    /**
     * Get prefixed meta key.
     *
     * @param string $key
     * @return string
     */
    private function getPrefixedMetaKey(string $key): string
    {
        return $this->meta_prefix . $key;
    }

    /**
     * Get prefixed tag key.
     *
     * @param string $key
     * @return string
     */
    private function getPrefixedTagKey(string $key): string
    {
        return $this->tag_prefix . $key;
    }

    /**
     * Get item key without prefix.
     *
     * @param string $key
     * @return string
     */
    private function getItemKeyWithoutPrefix(string $key): string
    {

        if (str_starts_with($key, $this->item_prefix)) {
            return substr($key, strlen($this->item_prefix));
        }

        return $key;

    }

    /**
     * Get unserialized item value, applying the allowed_classes option for PHP serialization.
     *
     * @param string $value
     * @param string $method
     * @return mixed
     */
    private function unserializeItemValue(string $value, string $method): mixed
    {

        if ($method === self::SERIALIZATION_METHOD_PHP) {
            return unserialize($value, ['allowed_classes' => $this->allowed_classes]);
        }

        return $this->unserializeValue($value, $method);

    }

    /**
     * @param string $key (Non-prefixed key)
     * @param mixed $value
     * @param array<string, mixed> $meta
     * @return BayfrontCacheItemInterface
     */
    private function returnCacheItemFromRedisValue(string $key, mixed $value, array $meta): BayfrontCacheItemInterface
    {

        if (!is_string($value)) {
            return new RedisCacheItem($key, null, false);
        }

        $config = json_decode(is_string($meta['config'] ?? null) ? $meta['config'] : '{}', true);

        if (!is_array($config)) {
            $config = [];
        }

        $meta['config'] = $config;

        /*
         * If no value exists in Redis, default to "none" (do not process value)
         */

        if (($config['compressed'] ?? false) === true) {
            $value = $this->decompressValue($value, is_string($config['compression'] ?? null) ? $config['compression'] : self::COMPRESSION_METHOD_NONE);
        }

        $value = $this->unserializeItemValue($value, is_string($config['serialization'] ?? null) ? $config['serialization'] : self::SERIALIZATION_METHOD_NONE);

        return new RedisCacheItem($key, $value, true, $meta);

    }

    /**
     * Prepare an item to be saved.
     *
     * Serialization and compression happen here, before a pipeline is started,
     * so that an exception thrown while serializing never leaves the connection in pipeline mode.
     *
     * Returns null if the item cannot be saved.
     *
     * @param BayfrontCacheItemInterface $item
     * @param int $time
     * @return array{key: string, item_key: string, meta_key: string, expired: bool, ttl: int|null, value: string, meta: array<string, mixed>, tags: array<int, string>, removed_tags: array<int, string>}|null
     */
    private function prepareItem(BayfrontCacheItemInterface $item, int $time): ?array
    {

        $prepared = [
            'key' => $item->getKey(),
            'item_key' => $this->getPrefixedItemKey($item->getKey()),
            'meta_key' => $this->getPrefixedMetaKey($item->getKey()),
            'expired' => false,
            'ttl' => null,
            'value' => '',
            'meta' => [],
            'tags' => [],
            'removed_tags' => []
        ];

        // Expiration

        $expires_at = $item->getExpirationTimestamp();

        if ($expires_at !== null) {

            $prepared['ttl'] = $expires_at - $time;

            if ($prepared['ttl'] <= 0) { // Already expired: remove any existing item
                $prepared['expired'] = true;
                return $prepared;
            }

        }

        // Config

        $config = array_merge([
            'compression' => $this->compression,
            'serialization' => $this->serialization
        ], $item->getConfig()); // Saved value overwrites defaults

        $compression = is_string($config['compression']) && self::isValidCompressionMethod($config['compression']) ? $config['compression'] : $this->compression;
        $serialization = is_string($config['serialization']) && self::isValidSerializationMethod($config['serialization']) ? $config['serialization'] : $this->serialization;

        // Serialization (record the method actually applied)

        $item_value = $item->get();

        if ($serialization === self::SERIALIZATION_METHOD_IGBINARY && !function_exists('igbinary_serialize')) {
            $serialization = self::SERIALIZATION_METHOD_PHP;
        }

        if ($serialization === self::SERIALIZATION_METHOD_NONE) {

            if (is_scalar($item_value) || $item_value === null) { // Saved as a string, as Redis would
                $item_value = (string)$item_value;
            } else { // Non-scalar values cannot be saved without serialization
                return null;
            }

        } else {
            $item_value = $this->serializeValue($item_value, $serialization);
        }

        // Compression (record whether it was actually applied)

        $compressed = false;

        if ($compression !== self::COMPRESSION_METHOD_NONE && strlen($item_value) >= $this->compression_min_bytes) {

            $compressed_value = $this->compressValue($item_value, $compression);

            if ($compressed_value !== $item_value) {
                $item_value = $compressed_value;
                $compressed = true;
            }

        }

        $config['compressed'] = $compressed;
        $config['compression'] = $compression;
        $config['serialization'] = $serialization;

        // Tags

        $tags = $this->normalizeTags(array_merge($this->config_tags, $item->getTags()));
        $removed_tags = array_values(array_diff($this->normalizeTags($item->getRemovedTags()), $tags)); // Never remove current or unremovable tags

        // Meta

        $created_at = $item->getCreatedAt();

        $prepared['value'] = $item_value;
        $prepared['tags'] = $tags;
        $prepared['removed_tags'] = $removed_tags;
        $prepared['meta'] = [
            'tags' => $this->encodeJson($tags),
            'hits' => $item->getHits(),
            'last_updated' => $time,
            'expires_at' => $expires_at ?? '',
            'config' => $this->encodeJson($config),
            'created_at' => $created_at ?? $time,
            'meta' => $this->encodeJson($item->getMeta()) // Always written so removed meta is not retained
        ];

        return $prepared;

    }

    /**
     * Get arguments for the save item Lua script.
     *
     * @param array{key: string, item_key: string, meta_key: string, expired: bool, ttl: int|null, value: string, meta: array<string, mixed>, tags: array<int, string>, removed_tags: array<int, string>} $prepared
     * @return array<int, mixed>
     */
    private function getSaveScriptArgs(array $prepared): array
    {

        $args = [
            $prepared['item_key'],
            $prepared['meta_key'],
            $this->getPrefixedLockKey($prepared['key']),
            $prepared['value'],
            $prepared['expired'] ? -1 : ($prepared['ttl'] ?? 0),
            $this->tag_prefix,
            $prepared['key'],
            count($prepared['tags'])
        ];

        foreach ($prepared['tags'] as $tag) {
            $args[] = $tag;
        }

        $args[] = count($prepared['removed_tags']);

        foreach ($prepared['removed_tags'] as $tag) {
            $args[] = $tag;
        }

        foreach ($prepared['meta'] as $field => $value) {
            $args[] = $field;
            $args[] = $value;
        }

        return $args;

    }

    /**
     * Encode value as JSON, substituting invalid UTF-8 characters.
     *
     * @param array<mixed> $value
     * @return string
     */
    private function encodeJson(array $value): string
    {
        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) ? $json : '[]';
    }

    /**
     * Save items.
     *
     * Each item is checked for a lock and saved atomically by a Lua script,
     * and all items are sent to Redis in a single pipeline.
     *
     * @param BayfrontCacheItemInterface[] $items
     * @return bool (True if all items were saved)
     * @throws RedisException
     */
    private function saveItems(array $items): bool
    {

        $success = true;
        $args_list = [];
        $time = time();

        foreach ($items as $item) {

            $prepared = $this->prepareItem($item, $time);

            if ($prepared === null) { // Item cannot be saved
                $success = false;
                continue;
            }

            $args_list[] = $this->getSaveScriptArgs($prepared);

        }

        if (empty($args_list)) {
            return false;
        }

        $sha = $this->getScriptSha($this->lua_save_item);

        /*
         * Everything which can throw (serialization, compression) happens above, before the pipeline starts.
         * Queued commands are only buffered locally until exec(), which returns the connection
         * to atomic mode even if it fails, so the connection is never left in pipeline mode.
         */

        $this->redis->multi(Redis::PIPELINE);

        foreach ($args_list as $args) {
            $this->redis->evalSha($sha, $args, 3);
        }

        $results = $this->redis->exec();

        foreach ($args_list as $i => $args) {

            $result = is_array($results) ? ($results[$i] ?? false) : false;

            if ($result === false) { // Script not yet cached by Redis (NOSCRIPT), or an error
                $result = $this->runScript($this->lua_save_item, $args, 3);
            }

            if ($result !== 1) { // 0 if locked
                $success = false;
            }

        }

        return $success;

    }

    /**
     * Create associative meta array from Lua result.
     *
     * @param mixed $meta
     * @return array<string, mixed>
     */
    private function createAssociativeMetaArray(mixed $meta): array
    {

        if (!is_array($meta)) {
            return [];
        }

        $meta = array_values($meta);

        $return = [];

        $count = count($meta);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            if (is_string($meta[$i])) {
                $return[$meta[$i]] = $meta[$i + 1];
            }
        }

        return $return;

    }

    /**
     * Iterate results in chunks of 3 and return an array of cache items.
     *
     * @param mixed $results
     * @return BayfrontCacheItemInterface[]
     */
    private function getLuaItems(mixed $results): array
    {

        if (!is_array($results)) {
            return [];
        }

        $items = [];

        foreach (array_chunk($results, 3) as $result_chunk) {

            // $result_chunk[0] = full item key name, $result_chunk[1] = item value, $result_chunk[2] = meta

            if (!is_string($result_chunk[0] ?? null)) {
                continue;
            }

            $items[] = $this->returnCacheItemFromRedisValue($this->getItemKeyWithoutPrefix($result_chunk[0]), $result_chunk[1] ?? false, $this->createAssociativeMetaArray($result_chunk[2] ?? []));

        }

        return $items;

    }

    /**
     * Get SHA1 hash of Lua script.
     *
     * @param string $script
     * @return string
     */
    private function getScriptSha(string $script): string
    {
        static $hashes = [];
        return $hashes[$script] ??= sha1($script);
    }

    /**
     * Run Lua script using its SHA1 hash, falling back to sending the full script if not yet cached by Redis.
     *
     * @param string $script
     * @param array<int, mixed> $args
     * @param int $num_keys
     * @return mixed
     * @throws RedisException
     */
    private function runScript(string $script, array $args, int $num_keys): mixed
    {

        try {

            $results = $this->redis->evalSha($this->getScriptSha($script), $args, $num_keys);

        } catch (RedisException $e) {

            if (str_contains($e->getMessage(), 'NOSCRIPT')) { // Fallback
                $results = false; // Redis may return false instead of throwing an error
            } else {
                throw $e;
            }

        }

        if ($results === false) {
            $results = $this->redis->eval($script, $args, $num_keys);
        }

        return $results;

    }

    /**
     * Iterate keys matching pattern using SCAN, calling $callback with each non-empty batch of keys.
     *
     * @param string $pattern
     * @param int $count
     * @param callable(array<int, string>): void $callback
     * @return void
     * @throws RedisException
     */
    private function scanKeys(string $pattern, int $count, callable $callback): void
    {

        $iterator = null;

        do {

            $keys = $this->redis->scan($iterator, $pattern, $count);

            if (is_array($keys) && !empty($keys)) {
                $callback(array_values(array_filter($keys, 'is_string')));
            }

        } while (!empty($iterator)); // Iterator is 0 when complete (or null on failure)

    }

    /**
     * Unlink keys, returning the number of keys removed.
     *
     * @param array<int, string> $keys
     * @return int
     * @throws RedisException
     */
    private function unlinkKeys(array $keys): int
    {

        if (empty($keys)) {
            return 0;
        }

        $result = $this->redis->unlink($keys);

        return is_int($result) ? $result : 0;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Lua scripts
     * |--------------------------------------------------------------------------
     */

    /**
     * Get single item with meta and increment hit counter.
     *
     * An item without meta is treated as a miss, so the hit counter never creates a meta key without a TTL.
     *
     * @var string
     */
    private string $lua_get_item = <<<'LUA'
-- Get meta and increment hit counter, or return nil if meta does not exist
local function get_meta(meta_key)
    local meta = redis.call('HGETALL', meta_key)
    if #meta == 0 then
        return nil
    end
    local hits = tostring(redis.call('HINCRBY', meta_key, 'hits', 1))
    for i = 1, #meta, 2 do
        if meta[i] == 'hits' then
            meta[i + 1] = hits
            return meta
        end
    end
    table.insert(meta, 'hits')
    table.insert(meta, hits)
    return meta
end
local value = redis.call('GET', KEYS[1])
local meta = {}
if value then
    meta = get_meta(KEYS[2])
    if not meta then
        value = false
        meta = {}
    end
end
return {value, meta}
LUA;

    /**
     * Get multiple items with meta by key and increment hit counter.
     *
     * @var string
     */
    private string $lua_get_items = <<<'LUA'
-- Get meta and increment hit counter, or return nil if meta does not exist
local function get_meta(meta_key)
    local meta = redis.call('HGETALL', meta_key)
    if #meta == 0 then
        return nil
    end
    local hits = tostring(redis.call('HINCRBY', meta_key, 'hits', 1))
    for i = 1, #meta, 2 do
        if meta[i] == 'hits' then
            meta[i + 1] = hits
            return meta
        end
    end
    table.insert(meta, 'hits')
    table.insert(meta, hits)
    return meta
end
local result = {}
for i = 1, #KEYS, 2 do
    local item_key = KEYS[i]
    local value = redis.call('GET', item_key)
    if value then
        local meta = get_meta(KEYS[i + 1])
        if meta then
            table.insert(result, item_key)
            table.insert(result, value)
            table.insert(result, meta)
        end
    end
end
return result
LUA;

    /**
     * Get multiple items with meta by tag and increment hit counter.
     *
     * Removes orphaned keys from the tag set.
     *
     * @var string
     */
    private string $lua_get_items_with_tag = <<<'LUA'
-- KEYS[1]: Prefixed tag key (e.g., tag|my-tag)
-- ARGV[1]: Item key prefix (e.g., item|)
-- ARGV[2]: Meta key prefix (e.g., meta|)
-- Get meta and increment hit counter, or return nil if meta does not exist
local function get_meta(meta_key)
    local meta = redis.call('HGETALL', meta_key)
    if #meta == 0 then
        return nil
    end
    local hits = tostring(redis.call('HINCRBY', meta_key, 'hits', 1))
    for i = 1, #meta, 2 do
        if meta[i] == 'hits' then
            meta[i + 1] = hits
            return meta
        end
    end
    table.insert(meta, 'hits')
    table.insert(meta, hits)
    return meta
end
local tag_key = KEYS[1]
local item_prefix = ARGV[1]
local meta_prefix = ARGV[2]
local keys = redis.call('SMEMBERS', tag_key)
local result = {}
local orphaned = {}
for _, full_key in ipairs(keys) do
    local item_key = item_prefix .. full_key
    local meta_key = meta_prefix .. full_key
    local value = redis.call('GET', item_key)
    local meta = nil
    if value then
        meta = get_meta(meta_key)
    end
    if meta then
        -- Store the full item key, value, and meta for the client
        table.insert(result, item_key)
        table.insert(result, value)
        table.insert(result, meta)
    else
        -- Mark for removal if the item doesn't exist
        table.insert(orphaned, full_key)
    end
end
-- Cleanup orphaned keys from the tag set
if #orphaned > 0 then
    for i = 1, #orphaned, 5000 do
        -- Slice the table in batches of 5000 to stay within the Lua stack limits
        local batch = {}
        for j = i, math.min(i + 4999, #orphaned) do
            table.insert(batch, orphaned[j])
        end
        redis.call('SREM', tag_key, unpack(batch))
    end
end
return result
LUA;

    /**
     * Delete tag and update all tagged item meta.
     *
     * @var string
     */
    private string $lua_delete_tag = <<<'LUA'
local tag_key = KEYS[1]
local meta_prefix = ARGV[1]
local tag_value = ARGV[2]
local members = redis.call('SMEMBERS', tag_key)
for i = 1, #members do
    local item_key = members[i]
    local meta_key = meta_prefix .. item_key
    local tags_json = redis.call('HGET', meta_key, 'tags')
    if tags_json then
        local ok, tags = pcall(cjson.decode, tags_json)
        if ok and type(tags) == 'table' then
            local new_tags = {}
            local found = false
            -- pairs() also handles tags saved as a JSON object by previous versions
            for _, t in pairs(tags) do
                if t ~= tag_value then
                    table.insert(new_tags, t)
                else
                    found = true
                end
            end
            if found then
                if #new_tags > 0 then
                    redis.call('HSET', meta_key, 'tags', cjson.encode(new_tags))
                else
                    redis.call('HSET', meta_key, 'tags', '[]')
                end
            end
        end
    end
end
redis.call('DEL', tag_key)
return #members
LUA;

    /**
     * Release lock if token matches.
     * Returns a 0 or 1.
     *
     * @var string
     */
    private string $lua_release_lock = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("del", KEYS[1])
else
    return 0
end
LUA;

    /**
     * Renew lock TTL if token matches.
     * Returns a 0 or 1.
     *
     * @var string
     */
    private string $lua_renew_lock = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("expire", KEYS[1], ARGV[2])
else
    return 0
end
LUA;

    /**
     * Save item, unless locked.
     * Returns 1 if saved, or 0 if locked.
     *
     * KEYS[1]: Prefixed item key
     * KEYS[2]: Prefixed meta key
     * KEYS[3]: Prefixed lock key
     * ARGV[1]: Item value
     * ARGV[2]: TTL in seconds (0 for no expiration, -1 if already expired)
     * ARGV[3]: Tag key prefix
     * ARGV[4]: Non-prefixed item key
     * ARGV[5]: Number of tags, followed by the tags,
     *          then the number of removed tags, followed by the removed tags,
     *          then the meta field/value pairs
     *
     * @var string
     */
    private string $lua_save_item = <<<'LUA'
if redis.call('EXISTS', KEYS[3]) == 1 then
    return 0
end
local ttl = tonumber(ARGV[2])
if ttl < 0 then
    redis.call('UNLINK', KEYS[1], KEYS[2])
    return 1
end
local i = 5
local count = tonumber(ARGV[i])
for j = i + 1, i + count do
    redis.call('SADD', ARGV[3] .. ARGV[j], ARGV[4])
end
i = i + count + 1
count = tonumber(ARGV[i])
for j = i + 1, i + count do
    redis.call('SREM', ARGV[3] .. ARGV[j], ARGV[4])
end
i = i + count + 1
redis.call('HSET', KEYS[2], unpack(ARGV, i))
if ttl > 0 then
    redis.call('EXPIRE', KEYS[2], ttl)
    redis.call('SET', KEYS[1], ARGV[1], 'EX', ttl)
else
    redis.call('PERSIST', KEYS[2])
    redis.call('SET', KEYS[1], ARGV[1])
end
return 1
LUA;

    /*
     * |--------------------------------------------------------------------------
     * | Public functions
     * |--------------------------------------------------------------------------
     */

    /**
     * @inheritDoc
     */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->config, $key, $default);
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    public function getItem(string $key): CacheItemInterface
    {

        $this->validateKey($key);

        $results = $this->runScript($this->lua_get_item, [$this->getPrefixedItemKey($key), $this->getPrefixedMetaKey($key)], 2);

        if (!is_array($results)) {
            return new RedisCacheItem($key, null, false);
        }

        return $this->returnCacheItemFromRedisValue($key, $results[0] ?? false, $this->createAssociativeMetaArray($results[1] ?? []));

    }

    /**
     * @inheritDoc
     * @return CacheItemInterface[]
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    public function getItems(array $keys = []): iterable
    {

        if (empty($keys)) {
            return [];
        }

        $lua_keys = [];

        foreach ($keys as $key) {
            $this->validateKey($key);
            $lua_keys[] = $this->getPrefixedItemKey($key);
            $lua_keys[] = $this->getPrefixedMetaKey($key);
        }

        return $this->getLuaItems($this->runScript($this->lua_get_items, $lua_keys, count($lua_keys)));

    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    public function hasItem(string $key): bool
    {
        $this->validateKey($key);
        return (bool)$this->redis->exists($this->getPrefixedItemKey($key));
    }

    /**
     * @inheritDoc
     *
     * Removes all items, metadata, tags and locks within this pool's prefix.
     *
     * @throws RedisException
     */
    public function clear(): bool
    {

        $found = false;
        $deleted = 0;

        foreach ([$this->item_prefix, $this->meta_prefix, $this->tag_prefix, $this->lock_prefix] as $prefix) {

            $this->scanKeys($this->escapePattern($prefix) . '*', 500, function (array $keys) use (&$found, &$deleted): void {
                $found = true;
                $deleted += $this->unlinkKeys($keys);
            });

        }

        return !$found || $deleted > 0;

    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    public function deleteItem(string $key): bool
    {

        /*
         * NOTE:
         * Tag set is not updated on delete since that would require two round trips to Redis.
         * Tag sets are not in-sync anyway since items can expire and self-delete.
         *
         * Orphaned items are removed from tag sets with getItemsWithTag()
         */

        $this->validateKey($key);

        return $this->unlinkKeys([$this->getPrefixedItemKey($key), $this->getPrefixedMetaKey($key)]) > 0;

    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    public function deleteItems(array $keys): bool
    {

        if (empty($keys)) {
            return true;
        }

        foreach ($keys as $key) {
            $this->validateKey($key);
        }

        $delete_keys = [];

        foreach ($keys as $key) {
            $delete_keys[] = $this->getPrefixedItemKey($key);
            $delete_keys[] = $this->getPrefixedMetaKey($key);
        }

        return $this->unlinkKeys($delete_keys) > 0;

    }

    /**
     * @inheritDoc
     *
     * Returns false if the item is locked, cannot be saved, or was not created by this library.
     *
     * @throws RedisException
     */
    public function save(CacheItemInterface $item): bool
    {

        if (!$item instanceof BayfrontCacheItemInterface) {
            return false;
        }

        return $this->saveItems([$item]);

    }

    /** @var array<string, BayfrontCacheItemInterface> */
    private array $deferred = [];

    /**
     * @inheritDoc
     *
     * Returns false if the item was not created by this library.
     */
    public function saveDeferred(CacheItemInterface $item): bool
    {

        if (!$item instanceof BayfrontCacheItemInterface) {
            return false;
        }

        $this->deferred[$item->getKey()] = $item; // Last deferred item for a key wins
        return true;

    }

    /**
     * @inheritDoc
     *
     * Returns false if any deferred item is locked or could not be saved.
     * Deferred items are cleared after each commit.
     *
     * @throws RedisException
     */
    public function commit(): bool
    {

        if (empty($this->deferred)) {
            return true;
        }

        $items = $this->deferred;
        $this->deferred = [];

        return $this->saveItems(array_values($items));

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function getItemsWithPrefix(string $prefix, int $batch_size = 500): array
    {

        $this->validateKey($prefix);

        $batch_size = max(1, $batch_size);
        $items = [];

        $this->scanKeys($this->escapePattern($this->getPrefixedItemKey($prefix)) . '*', $batch_size, function (array $keys) use (&$items, $batch_size): void {

            foreach (array_chunk($keys, $batch_size) as $chunk) {

                $lua_keys = [];

                foreach ($chunk as $key) {
                    $lua_keys[] = $key;
                    $lua_keys[] = $this->getPrefixedMetaKey($this->getItemKeyWithoutPrefix($key));
                }

                $items = array_merge($items, $this->getLuaItems($this->runScript($this->lua_get_items, $lua_keys, count($lua_keys))));

            }

        });

        return $items;

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function deleteItemsWithPrefix(string $prefix, int $batch_size = 500): bool
    {

        $this->validateKey($prefix);

        $batch_size = max(1, $batch_size);
        $found = false;
        $deleted = 0;

        $this->scanKeys($this->escapePattern($this->getPrefixedItemKey($prefix)) . '*', $batch_size, function (array $keys) use (&$found, &$deleted, $batch_size): void {

            $found = true;

            foreach (array_chunk($keys, $batch_size) as $chunk) {

                $delete_keys = [];

                foreach ($chunk as $key) {
                    $delete_keys[] = $key;
                    $delete_keys[] = $this->getPrefixedMetaKey($this->getItemKeyWithoutPrefix($key));
                }

                $deleted += $this->unlinkKeys($delete_keys);

            }

        });

        return !$found || $deleted > 0;

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function getItemsWithTag(string $tag): array
    {

        return $this->getLuaItems($this->runScript($this->lua_get_items_with_tag, [
            $this->getPrefixedTagKey($tag),
            $this->item_prefix,
            $this->meta_prefix
        ], 1));

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function deleteItemsWithTag(string $tag): bool
    {

        $items = $this->redis->sMembers($this->getPrefixedTagKey($tag));

        $batches = [];

        if (is_array($items)) {

            foreach (array_chunk($items, 500) as $chunk) {

                $delete_keys = [];

                foreach ($chunk as $key) {
                    $delete_keys[] = $this->getPrefixedItemKey((string)$key);
                    $delete_keys[] = $this->getPrefixedMetaKey((string)$key);
                }

                $batches[] = $delete_keys;

            }

        }

        $batches[] = [$this->getPrefixedTagKey($tag)];

        // Send all batches in a single pipeline (commands are only buffered locally until exec)

        $this->redis->multi(Redis::PIPELINE);

        foreach ($batches as $delete_keys) {
            $this->redis->unlink($delete_keys);
        }

        $results = $this->redis->exec();

        $deleted = 0;

        if (is_array($results)) {
            foreach ($results as $result) {
                $deleted += is_int($result) ? $result : 0;
            }
        }

        return $deleted > 0;

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function deleteTag(string $tag): int
    {

        $result = $this->runScript($this->lua_delete_tag, [
            $this->getPrefixedTagKey($tag),
            $this->meta_prefix,
            $tag
        ], 1);

        return is_int($result) ? $result : 0;

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function lockItem(string $key, ?string $token = null, ?int $ttl = null): false|string
    {

        if ($token === null) {
            $token = Str::uuid7();
        }

        if ($ttl === null) {
            $ttl = $this->lock_ttl;
        }

        if ($ttl <= 0) {
            return false;
        }

        $result = $this->redis->set($this->getPrefixedLockKey($key), $token, [
            'nx',
            'ex' => $ttl
        ]);

        if ($result === true) {
            return $token;
        }

        return false;

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function unlockItem(string $key, string $token): bool
    {
        return (bool)$this->runScript($this->lua_release_lock, [$this->getPrefixedLockKey($key), $token], 1);
    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function forceUnlockItem(string $key): bool
    {
        return $this->redis->del($this->getPrefixedLockKey($key)) > 0;
    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function renewItemLock(string $key, string $token, ?int $ttl = null): bool
    {

        if ($ttl === null) {
            $ttl = $this->lock_ttl;
        }

        if ($ttl <= 0) {
            return false;
        }

        return (bool)$this->runScript($this->lua_renew_lock, [$this->getPrefixedLockKey($key), $token, $ttl], 1);

    }

    /**
     * @inheritDoc
     * @throws RedisException
     */
    public function itemIsLocked(string $key): bool
    {
        return (bool)$this->redis->exists($this->getPrefixedLockKey($key));
    }

}
