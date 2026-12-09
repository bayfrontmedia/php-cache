<?php

namespace Bayfront\Cache\Tests;

use Bayfront\Cache\Items\RedisCacheItem;
use Bayfront\Cache\Utilities\CacheUtilities;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class RedisCacheItemTest extends TestCase
{

    public function testNewItemDefaults(): void
    {

        $item = new RedisCacheItem('key');

        $this->assertSame('key', $item->getKey());
        $this->assertNull($item->get());
        $this->assertFalse($item->isHit());
        $this->assertFalse($item->hasExpiration());
        $this->assertNull($item->getExpirationTimestamp());
        $this->assertNull($item->getTimeUntilExpiration());
        $this->assertSame([], $item->getTags());
        $this->assertSame([], $item->getMeta());
        $this->assertSame(0, $item->getHits());
        $this->assertNull($item->getCreatedAt());
        $this->assertNull($item->getLastUpdated());
        $this->assertSame([], $item->getConfig());

    }

    public function testConstructFromRedisMeta(): void
    {

        $item = new RedisCacheItem('key', 'value', true, [
            'tags' => '["a","b"]',
            'meta' => '{"x":1}',
            'hits' => '3',
            'created_at' => '1700000000',
            'last_updated' => '1700000100',
            'expires_at' => '',
            'config' => ['compression' => 'gzip', 'serialization' => 'php']
        ]);

        $this->assertTrue($item->isHit());
        $this->assertSame('value', $item->get());
        $this->assertSame(['a', 'b'], $item->getTags());
        $this->assertSame(['x' => 1], $item->getMeta());
        $this->assertSame(3, $item->getHits());
        $this->assertSame(1700000000, $item->getCreatedAt());
        $this->assertSame(1700000100, $item->getLastUpdated());
        $this->assertNull($item->getExpirationTimestamp());
        $this->assertSame('gzip', $item->getCompressionMethod());
        $this->assertSame('php', $item->getSerializationMethod());

    }

    public function testConstructFromLegacyTagObject(): void
    {
        $item = new RedisCacheItem('key', 'value', true, [
            'tags' => '{"0":"a","2":"b"}'
        ]);

        $this->assertSame(['a', 'b'], $item->getTags());
    }

    public function testConstructWithInvalidJsonDoesNotFail(): void
    {

        $item = new RedisCacheItem('key', 'value', true, [
            'tags' => 'not json',
            'meta' => '',
            'config' => 'not json'
        ]);

        $this->assertSame([], $item->getTags());
        $this->assertSame([], $item->getMeta());
        $this->assertSame([], $item->getConfig());

    }

    public function testExpiresAfterSeconds(): void
    {

        $item = (new RedisCacheItem('key'))->expiresAfter(60);

        $this->assertTrue($item->hasExpiration());
        $this->assertEqualsWithDelta(time() + 60, $item->getExpirationTimestamp(), 1);
        $this->assertEqualsWithDelta(60, $item->getTimeUntilExpiration(), 1);

        $item->expiresAfter(null);
        $this->assertFalse($item->hasExpiration());

    }

    public function testExpiresAfterInterval(): void
    {
        $item = (new RedisCacheItem('key'))->expiresAfter(new DateInterval('PT1H'));
        $this->assertEqualsWithDelta(time() + 3600, $item->getExpirationTimestamp(), 1);
    }

    public function testExpiresAt(): void
    {

        $date = new DateTimeImmutable('+1 day');

        $item = (new RedisCacheItem('key'))->expiresAt($date);
        $this->assertSame($date->getTimestamp(), $item->getExpirationTimestamp());

        $item->expiresAt(null);
        $this->assertNull($item->getExpirationTimestamp());

    }

    public function testTags(): void
    {

        $item = new RedisCacheItem('key');

        $item->setTags(['a', 'b']);
        $item->addTags(['b', 'c']);

        $this->assertSame(['a', 'b', 'c'], $item->getTags());
        $this->assertTrue($item->hasTag('a'));
        $this->assertTrue($item->hasAnyTags(['x', 'c']));
        $this->assertTrue($item->hasAllTags(['a', 'c']));
        $this->assertFalse($item->hasAllTags(['a', 'x']));

        $item->removeTags(['a']);

        $this->assertSame(['b', 'c'], $item->getTags());
        $this->assertSame(['a'], $item->getRemovedTags());

        $item->setTags(['c']);

        $this->assertSame(['a', 'b'], $item->getRemovedTags());

    }

    public function testReAddedTagIsNoLongerRemoved(): void
    {

        $item = (new RedisCacheItem('key'))->setTags(['a', 'b']);

        $item->removeTags(['a']);
        $item->addTags(['a']);

        $this->assertSame([], $item->getRemovedTags());

        $item->removeTags(['b']);
        $item->setTags(['a', 'b']);

        $this->assertSame([], $item->getRemovedTags());

    }

    public function testMeta(): void
    {

        $item = new RedisCacheItem('key');

        $item->setMeta(['a' => 1, 'b' => ['nested' => true]]);
        $item->addMeta(['c' => 3]);

        $this->assertSame(['a' => 1, 'b' => ['nested' => true], 'c' => 3], $item->getMeta());
        $this->assertTrue($item->getMetaValue('b.nested'));
        $this->assertSame('default', $item->getMetaValue('missing', 'default'));
        $this->assertTrue($item->hasMeta('c'));

        $item->removeMeta(['c']);

        $this->assertFalse($item->hasMeta('c'));
        $this->assertSame(['c'], $item->getRemovedMetaKeys());

    }

    public function testSetMetaWithNestedArraysTracksRemovedKeys(): void
    {

        $item = (new RedisCacheItem('key'))->setMeta(['a' => ['x' => 1], 'b' => ['y' => 2]]);

        // Changing a value does not mark the key as removed, and nested arrays emit no warnings
        $item->setMeta(['a' => ['x' => 2]]);

        $this->assertSame(['b'], $item->getRemovedMetaKeys());

    }

    public function testCompressionAndSerializationMethods(): void
    {

        $item = new RedisCacheItem('key');

        $item->setCompressionMethod(CacheUtilities::COMPRESSION_METHOD_ZLIB);
        $item->setSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_NONE);

        $this->assertSame(CacheUtilities::COMPRESSION_METHOD_ZLIB, $item->getCompressionMethod());
        $this->assertSame(CacheUtilities::SERIALIZATION_METHOD_NONE, $item->getSerializationMethod());

        // Invalid methods are ignored
        $item->setCompressionMethod('invalid');
        $item->setSerializationMethod('invalid');

        $this->assertSame(CacheUtilities::COMPRESSION_METHOD_ZLIB, $item->getCompressionMethod());
        $this->assertSame(CacheUtilities::SERIALIZATION_METHOD_NONE, $item->getSerializationMethod());

    }

}
