<?php

namespace Bayfront\Cache\Tests;

use Bayfront\Cache\Adapters\RedisAdapter;
use Bayfront\Cache\Exceptions\CacheException;
use Bayfront\Cache\Exceptions\InvalidArgumentException;
use Bayfront\Cache\Interfaces\CacheItemInterface;
use Bayfront\Cache\Utilities\CacheUtilities;
use DateInterval;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use stdClass;

/**
 * Integration tests requiring a Redis server.
 *
 * Set the REDIS_HOST and REDIS_PORT environment variables to use a server other than 127.0.0.1:6379.
 * Tests are skipped if Redis is unavailable.
 */
class RedisAdapterTest extends TestCase
{

    private Redis $redis;
    private string $prefix;
    private RedisAdapter $pool;

    /**
     * @throws CacheException
     */
    protected function setUp(): void
    {

        if (!extension_loaded('redis')) {
            $this->markTestSkipped('Redis extension is not installed');
        }

        $host = getenv('REDIS_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('REDIS_PORT') ?: 6379);

        $this->redis = new Redis();

        try {
            if (!@$this->redis->connect($host, $port, 1.0)) {
                $this->markTestSkipped('Unable to connect to Redis at ' . $host . ':' . $port);
            }
        } catch (RedisException $e) {
            $this->markTestSkipped('Unable to connect to Redis at ' . $host . ':' . $port . ' (' . $e->getMessage() . ')');
        }

        $this->prefix = 'php-cache-test-' . bin2hex(random_bytes(6)) . ':';
        $this->pool = new RedisAdapter($this->redis, ['prefix' => $this->prefix]);

    }

    /**
     * @throws RedisException
     */
    protected function tearDown(): void
    {

        if (!isset($this->prefix)) {
            return;
        }

        $iterator = null;

        do {

            $keys = $this->redis->scan($iterator, $this->prefix . '*', 1000);

            if (is_array($keys) && !empty($keys)) {
                $this->redis->del($keys);
            }

        } while (!empty($iterator));

        $this->redis->close();

    }

    /**
     * Get item from pool as a library cache item.
     *
     * @param string $key
     * @param RedisAdapter|null $pool
     * @return CacheItemInterface
     * @throws InvalidArgumentException
     * @throws RedisException
     */
    private function item(string $key, ?RedisAdapter $pool = null): CacheItemInterface
    {

        $item = ($pool ?? $this->pool)->getItem($key);

        if (!$item instanceof CacheItemInterface) {
            $this->fail('Item is not an instance of ' . CacheItemInterface::class);
        }

        return $item;

    }

    /**
     * Get keys of items.
     *
     * @param iterable<\Psr\Cache\CacheItemInterface> $items
     * @return array<int, string>
     */
    private function keys(iterable $items): array
    {

        $keys = [];

        foreach ($items as $item) {
            $keys[] = $item->getKey();
        }

        sort($keys);

        return $keys;

    }

    /**
     * Get raw meta field from Redis.
     *
     * @param string $key
     * @param string $field
     * @return mixed
     * @throws RedisException
     */
    private function rawMeta(string $key, string $field): mixed
    {
        return $this->redis->hGet($this->prefix . 'meta|' . $key, $field);
    }

    /**
     * Get raw config JSON from Redis.
     *
     * @param string $key
     * @return string
     * @throws RedisException
     */
    private function rawConfig(string $key): string
    {
        $config = $this->rawMeta($key, 'config');
        return is_string($config) ? $config : '';
    }

    /*
     * |--------------------------------------------------------------------------
     * | Configuration
     * |--------------------------------------------------------------------------
     */

    public function testInvalidCompressionMethodThrowsCacheException(): void
    {
        $this->expectException(CacheException::class);
        new RedisAdapter($this->redis, ['compression' => 'invalid']);
    }

    public function testInvalidSerializationMethodThrowsCacheException(): void
    {
        $this->expectException(CacheException::class);
        new RedisAdapter($this->redis, ['serialization' => 'invalid']);
    }

    /**
     * @throws CacheException
     */
    public function testStringableMethodConfigIsAccepted(): void
    {

        $method = new class {
            public function __toString(): string
            {
                return 'zlib';
            }
        };

        $pool = new RedisAdapter($this->redis, ['prefix' => $this->prefix, 'compression' => $method, 'compression_min_bytes' => 0]);

        $this->assertTrue($pool->save($this->item('key', $pool)->set('value')));
        $this->assertSame(CacheUtilities::COMPRESSION_METHOD_ZLIB, $this->item('key', $pool)->getCompressionMethod());

    }

    public function testNonScalarMethodConfigThrowsTypeError(): void
    {
        $this->expectException(\TypeError::class);
        new RedisAdapter($this->redis, ['compression' => ['gzip']]);
    }

    public function testGetConfig(): void
    {
        $this->assertSame($this->prefix, $this->pool->getConfig('prefix'));
        $this->assertSame(CacheUtilities::COMPRESSION_METHOD_GZIP, $this->pool->getConfig('compression'));
        $this->assertSame('default', $this->pool->getConfig('missing', 'default'));
    }

    /*
     * |--------------------------------------------------------------------------
     * | PSR-6
     * |--------------------------------------------------------------------------
     */

    public function testGetItemMiss(): void
    {

        $item = $this->item('missing');

        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
        $this->assertFalse($this->pool->hasItem('missing'));

    }

    public function testSaveAndGetItem(): void
    {

        $item = $this->item('key')
            ->set(['value' => 1])
            ->setTags(['tag'])
            ->setMeta(['meta' => 'value']);

        $this->assertTrue($this->pool->save($item));
        $this->assertTrue($this->pool->hasItem('key'));

        $item = $this->item('key');

        $this->assertTrue($item->isHit());
        $this->assertSame(['value' => 1], $item->get());
        $this->assertSame(['tag'], $item->getTags());
        $this->assertSame(['meta' => 'value'], $item->getMeta());
        $this->assertSame(1, $item->getHits());
        $this->assertNotNull($item->getCreatedAt());
        $this->assertNotNull($item->getLastUpdated());

        $this->assertSame(2, $this->item('key')->getHits());

    }

    public function testInvalidKeyThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pool->getItem('invalid:key');
    }

    public function testGetItemsReturnsHits(): void
    {

        $this->pool->save($this->item('a')->set('a'));
        $this->pool->save($this->item('b')->set('b'));

        $this->assertSame([], $this->pool->getItems());
        $this->assertSame(['a', 'b'], $this->keys($this->pool->getItems(['a', 'b', 'missing'])));

    }

    public function testDeleteItemAndItems(): void
    {

        $this->pool->save($this->item('a')->set('a'));
        $this->pool->save($this->item('b')->set('b'));
        $this->pool->save($this->item('c')->set('c'));

        $this->assertTrue($this->pool->deleteItem('a'));
        $this->assertFalse($this->pool->hasItem('a'));

        $this->assertTrue($this->pool->deleteItems(['b', 'c']));
        $this->assertFalse($this->pool->hasItem('b'));
        $this->assertFalse($this->pool->hasItem('c'));

        $this->assertTrue($this->pool->deleteItems([]));

    }

    public function testItemWithExpiration(): void
    {

        $this->pool->save($this->item('key')->set('value')->expiresAfter(new DateInterval('PT1H')));

        $this->assertEqualsWithDelta(3600, $this->redis->ttl($this->prefix . 'item|key'), 2);
        $this->assertEqualsWithDelta(3600, $this->redis->ttl($this->prefix . 'meta|key'), 2);

        $item = $this->item('key');

        $this->assertTrue($item->hasExpiration());
        $this->assertEqualsWithDelta(3600, $item->getTimeUntilExpiration(), 2);

        // Removing the expiration persists the item
        $this->pool->save($item->expiresAt(null));

        $this->assertSame(-1, $this->redis->ttl($this->prefix . 'item|key'));
        $this->assertSame(-1, $this->redis->ttl($this->prefix . 'meta|key'));

    }

    public function testExpiredItemIsNotSaved(): void
    {

        $this->assertTrue($this->pool->save($this->item('past')->set('value')->expiresAfter(-10)));
        $this->assertFalse($this->pool->hasItem('past'));

        $this->assertTrue($this->pool->save($this->item('zero')->set('value')->expiresAfter(0)));
        $this->assertFalse($this->pool->hasItem('zero'));

    }

    public function testSavingExpiredItemRemovesExistingItem(): void
    {

        $this->pool->save($this->item('key')->set('value'));
        $this->assertTrue($this->pool->hasItem('key'));

        $this->pool->save($this->item('key')->expiresAt((new \DateTimeImmutable())->setTimestamp(time() - 60)));

        $this->assertFalse($this->pool->hasItem('key'));
        $this->assertSame(0, $this->redis->exists($this->prefix . 'meta|key'));

    }

    public function testClear(): void
    {

        $this->pool->save($this->item('a')->set('a')->setTags(['tag']));
        $this->pool->lockItem('a');

        $this->assertTrue($this->pool->clear());
        $this->assertFalse($this->pool->hasItem('a'));
        $this->assertFalse($this->pool->itemIsLocked('a'));
        $this->assertSame([], $this->redis->keys($this->prefix . '*'));

        $this->assertTrue($this->pool->clear()); // Nothing to clear

    }

    public function testClearDoesNotRemoveOtherPoolsOrKeys(): void
    {

        $other = new RedisAdapter($this->redis, ['prefix' => $this->prefix . 'other']);

        $this->pool->save($this->item('a')->set('a'));
        $other->save($this->item('b', $other)->set('b'));
        $this->redis->set($this->prefix . 'unrelated', 'value');

        $this->pool->clear();

        $this->assertFalse($this->pool->hasItem('a'));
        $this->assertTrue($other->hasItem('b'));
        $this->assertSame(1, $this->redis->exists($this->prefix . 'unrelated'));

    }

    /*
     * |--------------------------------------------------------------------------
     * | Deferred
     * |--------------------------------------------------------------------------
     */

    public function testSaveDeferredAndCommit(): void
    {

        $this->assertTrue($this->pool->saveDeferred($this->item('a')->set('a')));
        $this->assertTrue($this->pool->saveDeferred($this->item('b')->set('b')));

        $this->assertFalse($this->pool->hasItem('a'));

        $this->assertTrue($this->pool->commit());

        $this->assertSame('a', $this->item('a')->get());
        $this->assertSame('b', $this->item('b')->get());

    }

    public function testCommitClearsDeferredItems(): void
    {

        $this->pool->saveDeferred($this->item('key')->set('old'));
        $this->pool->commit();

        $this->pool->save($this->item('key')->set('new'));

        // A second commit must not save the previously deferred item again
        $this->assertTrue($this->pool->commit());
        $this->assertSame('new', $this->item('key')->get());

    }

    public function testCommitReturnsFalseWhenItemIsLocked(): void
    {

        $this->pool->lockItem('locked');

        $this->pool->saveDeferred($this->item('locked')->set('value'));
        $this->pool->saveDeferred($this->item('unlocked')->set('value'));

        $this->assertFalse($this->pool->commit());
        $this->assertFalse($this->pool->hasItem('locked'));
        $this->assertTrue($this->pool->hasItem('unlocked'));

    }

    /*
     * |--------------------------------------------------------------------------
     * | Serialization and compression
     * |--------------------------------------------------------------------------
     */

    /**
     * @return array<string, array{string, string}>
     */
    public function methodProvider(): array
    {

        $cases = [];

        foreach ([CacheUtilities::COMPRESSION_METHOD_BZIP2, CacheUtilities::COMPRESSION_METHOD_GZIP, CacheUtilities::COMPRESSION_METHOD_ZLIB, CacheUtilities::COMPRESSION_METHOD_NONE] as $compression) {
            foreach ([CacheUtilities::SERIALIZATION_METHOD_IGBINARY, CacheUtilities::SERIALIZATION_METHOD_PHP] as $serialization) {
                $cases[$compression . '/' . $serialization] = [$compression, $serialization];
            }
        }

        return $cases;

    }

    /**
     * @dataProvider methodProvider
     * @throws CacheException
     */
    public function testRoundTripWithMethods(string $compression, string $serialization): void
    {

        $pool = new RedisAdapter($this->redis, [
            'prefix' => $this->prefix,
            'compression' => $compression,
            'serialization' => $serialization,
            'compression_min_bytes' => 10
        ]);

        $value = ['text' => str_repeat('value ', 100), 'int' => 1, 'float' => 1.5, 'bool' => false, 'null' => null];

        $this->assertTrue($pool->save($this->item('key', $pool)->set($value)));
        $this->assertSame($value, $this->item('key', $pool)->get());

    }

    public function testCompressionIsRecordedOnlyWhenApplied(): void
    {

        $this->pool->save($this->item('small')->set('small'));
        $this->pool->save($this->item('large')->set(str_repeat('large ', 1000)));

        $this->assertStringContainsString('"compressed":false', $this->rawConfig('small'));
        $this->assertStringContainsString('"compressed":true', $this->rawConfig('large'));
        $this->assertSame(str_repeat('large ', 1000), $this->item('large')->get());

    }

    public function testItemMethodsOverridePoolDefaults(): void
    {

        $this->pool->save($this->item('key')
            ->set('raw value')
            ->setSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_NONE)
            ->setCompressionMethod(CacheUtilities::COMPRESSION_METHOD_NONE));

        $this->assertSame('raw value', $this->redis->get($this->prefix . 'item|key'));

        $item = $this->item('key');

        $this->assertSame('raw value', $item->get());
        $this->assertSame(CacheUtilities::SERIALIZATION_METHOD_NONE, $item->getSerializationMethod());

    }

    public function testEmptyStringWithoutSerializationIsHit(): void
    {

        $this->pool->save($this->item('key')->set('')->setSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_NONE)->setTags(['tag']));

        $item = $this->item('key');

        $this->assertTrue($item->isHit());
        $this->assertSame('', $item->get());
        $this->assertSame(['tag'], $item->getTags());
        $this->assertSame(['key'], $this->keys($this->pool->getItems(['key'])));

    }

    public function testNonScalarWithoutSerializationIsNotSaved(): void
    {
        $this->assertFalse($this->pool->save($this->item('key')->set(['array'])->setSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_NONE)));
        $this->assertFalse($this->pool->hasItem('key'));
    }

    public function testSerializationExceptionDoesNotBreakConnection(): void
    {

        try {
            $this->pool->save($this->item('closure')->set(function () {
            }));
            $this->fail('Expected exception when serializing a closure');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Closure', $e->getMessage());
        }

        // The connection must not be left in pipeline mode
        $this->assertTrue($this->pool->save($this->item('key')->set('value')));
        $this->assertSame('value', $this->item('key')->get());

    }

    public function testSaveForeignItemReturnsFalse(): void
    {

        $item = new class implements \Psr\Cache\CacheItemInterface {

            public function getKey(): string
            {
                return 'foreign';
            }

            public function get(): mixed
            {
                return null;
            }

            public function isHit(): bool
            {
                return false;
            }

            public function set(mixed $value): static
            {
                return $this;
            }

            public function expiresAt(?DateTimeInterface $expiration): static
            {
                return $this;
            }

            public function expiresAfter(DateInterval|int|null $time): static
            {
                return $this;
            }

        };

        $this->assertFalse($this->pool->save($item));
        $this->assertFalse($this->pool->saveDeferred($item));

    }

    /**
     * @throws CacheException
     */
    public function testAllowedClasses(): void
    {

        $object = new stdClass();
        $object->name = 'value';

        $this->pool->save($this->item('key')->set($object));

        $this->assertEquals($object, $this->item('key')->get());

        $restricted = new RedisAdapter($this->redis, [
            'prefix' => $this->prefix,
            'allowed_classes' => false
        ]);

        $this->assertInstanceOf('__PHP_Incomplete_Class', $this->item('key', $restricted)->get());

    }

    /*
     * |--------------------------------------------------------------------------
     * | Meta
     * |--------------------------------------------------------------------------
     */

    public function testRemovingAllMetaIsSaved(): void
    {

        $this->pool->save($this->item('key')->set('value')->setMeta(['a' => 1]));
        $this->assertSame(['a' => 1], $this->item('key')->getMeta());

        $this->pool->save($this->item('key')->setMeta([]));
        $this->assertSame([], $this->item('key')->getMeta());

        $this->pool->save($this->item('key')->setMeta(['b' => 2]));
        $this->pool->save($this->item('key')->removeMeta(['b']));
        $this->assertSame([], $this->item('key')->getMeta());

    }

    public function testItemWithoutMetaIsMissAndDoesNotCreateMeta(): void
    {

        $this->pool->save($this->item('key')->set('value')->setTags(['tag']));
        $this->redis->del($this->prefix . 'meta|key');

        $this->assertFalse($this->item('key')->isHit());
        $this->assertSame([], $this->pool->getItems(['key']));
        $this->assertSame([], $this->pool->getItemsWithTag('tag'));
        $this->assertSame([], $this->pool->getItemsWithPrefix('k'));

        // The hit counter must not create a meta key without a TTL
        $this->assertSame(0, $this->redis->exists($this->prefix . 'meta|key'));

    }

    /*
     * |--------------------------------------------------------------------------
     * | Tags
     * |--------------------------------------------------------------------------
     */

    /**
     * @throws CacheException
     */
    public function testTagsAreSavedAsJsonList(): void
    {

        $pool = new RedisAdapter($this->redis, [
            'prefix' => $this->prefix,
            'tags' => ['default', 'a']
        ]);

        $pool->save($this->item('key', $pool)->set('value')->setTags(['a', 'b', 'a', 'c']));

        $this->assertSame('["default","a","b","c"]', $this->rawMeta('key', 'tags'));

    }

    public function testGetAndDeleteItemsWithTag(): void
    {

        $this->pool->save($this->item('a')->set('a')->setTags(['tag', 'other']));
        $this->pool->save($this->item('b')->set('b')->setTags(['tag']));
        $this->pool->save($this->item('c')->set('c')->setTags(['other']));

        $this->assertSame(['a', 'b'], $this->keys($this->pool->getItemsWithTag('tag')));

        $this->assertTrue($this->pool->deleteItemsWithTag('tag'));

        $this->assertFalse($this->pool->hasItem('a'));
        $this->assertFalse($this->pool->hasItem('b'));
        $this->assertTrue($this->pool->hasItem('c'));
        $this->assertFalse($this->pool->deleteItemsWithTag('missing'));

    }

    public function testGetItemsWithTagRemovesOrphans(): void
    {

        $this->pool->save($this->item('a')->set('a')->setTags(['tag']));
        $this->pool->save($this->item('b')->set('b')->setTags(['tag']));
        $this->pool->deleteItem('a');

        $this->assertSame(['b'], $this->keys($this->pool->getItemsWithTag('tag')));
        $this->assertSame(['b'], $this->redis->sMembers($this->prefix . 'tag|tag'));

    }

    public function testDeleteTag(): void
    {

        $this->pool->save($this->item('a')->set('a')->setTags(['x', 'y', 'z']));
        $this->pool->save($this->item('b')->set('b')->setTags(['x']));

        $this->assertSame(2, $this->pool->deleteTag('x'));

        $this->assertSame(['y', 'z'], $this->item('a')->getTags());
        $this->assertSame([], $this->item('b')->getTags());
        $this->assertSame([], $this->pool->getItemsWithTag('x'));
        $this->assertSame(0, $this->pool->deleteTag('missing'));

    }

    public function testDeleteTagWithLegacyTagObject(): void
    {

        $this->pool->save($this->item('a')->set('a')->setTags(['x', 'y']));

        // Tags saved as a JSON object by previous versions
        $this->redis->hSet($this->prefix . 'meta|a', 'tags', '{"0":"x","2":"y"}');

        $this->pool->deleteTag('x');

        $this->assertSame(['y'], $this->item('a')->getTags());

    }

    public function testReAddedTagRemainsIndexed(): void
    {

        $this->pool->save($this->item('key')->set('value')->setTags(['a', 'b']));

        $item = $this->item('key');
        $item->removeTags(['a']);
        $item->addTags(['a']);
        $this->pool->save($item);

        $this->assertSame(['key'], $this->keys($this->pool->getItemsWithTag('a')));

    }

    public function testRemovedTagIsUnindexed(): void
    {

        $this->pool->save($this->item('key')->set('value')->setTags(['a', 'b']));
        $this->pool->save($this->item('key')->removeTags(['a']));

        $this->assertSame([], $this->pool->getItemsWithTag('a'));
        $this->assertSame(['b'], $this->item('key')->getTags());

    }

    /**
     * @throws CacheException
     */
    public function testUnremovableTagRemainsIndexed(): void
    {

        $pool = new RedisAdapter($this->redis, [
            'prefix' => $this->prefix,
            'tags' => ['default']
        ]);

        $pool->save($this->item('key', $pool)->set('value'));
        $pool->save($this->item('key', $pool)->removeTags(['default']));

        $this->assertSame(['key'], $this->keys($pool->getItemsWithTag('default')));
        $this->assertSame(['default'], $this->item('key', $pool)->getTags());

    }

    /*
     * |--------------------------------------------------------------------------
     * | Prefix
     * |--------------------------------------------------------------------------
     */

    public function testGetAndDeleteItemsWithPrefix(): void
    {

        $this->pool->save($this->item('user.1')->set(1));
        $this->pool->save($this->item('user.2')->set(2));
        $this->pool->save($this->item('post.1')->set(3));

        $this->assertSame(['user.1', 'user.2'], $this->keys($this->pool->getItemsWithPrefix('user.', 1)));

        $this->assertTrue($this->pool->deleteItemsWithPrefix('user.', 1));

        $this->assertFalse($this->pool->hasItem('user.1'));
        $this->assertFalse($this->pool->hasItem('user.2'));
        $this->assertTrue($this->pool->hasItem('post.1'));
        $this->assertTrue($this->pool->deleteItemsWithPrefix('missing'));

    }

    public function testPrefixGlobCharactersAreLiteral(): void
    {

        $this->pool->save($this->item('a*1')->set(1));
        $this->pool->save($this->item('ab1')->set(2));
        $this->pool->save($this->item('a?1')->set(3));
        $this->pool->save($this->item('a[b]1')->set(4));

        $this->assertSame(['a*1'], $this->keys($this->pool->getItemsWithPrefix('a*')));
        $this->assertSame(['a[b]1'], $this->keys($this->pool->getItemsWithPrefix('a[b]')));

        $this->pool->deleteItemsWithPrefix('a?');

        $this->assertFalse($this->pool->hasItem('a?1'));
        $this->assertTrue($this->pool->hasItem('ab1'));
        $this->assertTrue($this->pool->hasItem('a*1'));

    }

    public function testPrefixMethodsValidatePrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pool->getItemsWithPrefix('');
    }

    public function testInvalidBatchSizeDoesNotFail(): void
    {
        $this->pool->save($this->item('key')->set('value'));
        $this->assertSame(['key'], $this->keys($this->pool->getItemsWithPrefix('k', 0)));
        $this->assertTrue($this->pool->deleteItemsWithPrefix('k', 0));
    }

    /*
     * |--------------------------------------------------------------------------
     * | Locking
     * |--------------------------------------------------------------------------
     */

    public function testLocking(): void
    {

        $this->pool->save($this->item('key')->set('original'));

        $token = $this->pool->lockItem('key');

        $this->assertIsString($token);
        $this->assertTrue($this->pool->itemIsLocked('key'));
        $this->assertFalse($this->pool->lockItem('key')); // Already locked

        $this->assertFalse($this->pool->save($this->item('key')->set('updated')));
        $this->assertSame('original', $this->item('key')->get());

        $this->assertFalse($this->pool->unlockItem('key', 'wrong-token'));
        $this->assertTrue($this->pool->unlockItem('key', $token));
        $this->assertFalse($this->pool->itemIsLocked('key'));

        $this->assertTrue($this->pool->save($this->item('key')->set('updated')));
        $this->assertSame('updated', $this->item('key')->get());

    }

    public function testLockWithTokenAndTtl(): void
    {

        $this->assertSame('token', $this->pool->lockItem('key', 'token', 100));
        $this->assertEqualsWithDelta(100, $this->redis->ttl($this->prefix . 'lock|key'), 1);

        $this->assertFalse($this->pool->renewItemLock('key', 'wrong-token', 500));
        $this->assertTrue($this->pool->renewItemLock('key', 'token', 500));
        $this->assertEqualsWithDelta(500, $this->redis->ttl($this->prefix . 'lock|key'), 1);

        $this->assertFalse($this->pool->renewItemLock('key', 'token', 0));
        $this->assertFalse($this->pool->lockItem('other', null, 0));

    }

    public function testForceUnlock(): void
    {
        $this->pool->lockItem('key');
        $this->assertTrue($this->pool->forceUnlockItem('key'));
        $this->assertFalse($this->pool->itemIsLocked('key'));
        $this->assertFalse($this->pool->forceUnlockItem('key'));
    }

    public function testSaveAndCommitAfterScriptFlush(): void
    {

        $this->pool->save($this->item('a')->set('a'));

        $this->redis->script('flush');

        $this->assertTrue($this->pool->save($this->item('b')->set('b')->setTags(['t'])));

        $this->redis->script('flush');

        $this->pool->saveDeferred($this->item('c')->set('c'));
        $this->pool->saveDeferred($this->item('d')->set('d')->expiresAfter(60));
        $this->assertTrue($this->pool->commit());

        $this->assertSame(['b', 'c', 'd'], $this->keys($this->pool->getItems(['b', 'c', 'd'])));
        $this->assertSame(['b'], $this->keys($this->pool->getItemsWithTag('t')));
        $this->assertEqualsWithDelta(60, $this->redis->ttl($this->prefix . 'item|d'), 1);

    }

    public function testScriptsAreReloadedAfterScriptFlush(): void
    {

        $this->pool->save($this->item('key')->set('value'));
        $this->item('key');

        $this->redis->script('flush');

        $this->assertSame('value', $this->item('key')->get());

    }

}
