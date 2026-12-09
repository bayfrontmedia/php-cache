<?php

namespace Bayfront\Cache\Tests;

use Bayfront\Cache\Exceptions\InvalidArgumentException;
use Bayfront\Cache\Utilities\CacheUtilities;
use PHPUnit\Framework\TestCase;
use stdClass;
use TypeError;

/**
 * Exposes protected utility methods for testing.
 */
class TestableCacheUtilities extends CacheUtilities
{

    /**
     * @throws InvalidArgumentException
     */
    public function validate(string $key): void
    {
        $this->validateKey($key);
    }

    public function compress(mixed $value, string $method): string
    {
        return $this->compressValue($value, $method);
    }

    public function decompress(mixed $value, string $method): string
    {
        return $this->decompressValue($value, $method);
    }

    public function serialize(mixed $value, string $method): string
    {
        return $this->serializeValue($value, $method);
    }

    public function unserialize(string $value, string $method): mixed
    {
        return $this->unserializeValue($value, $method);
    }

}

class CacheUtilitiesTest extends TestCase
{

    private TestableCacheUtilities $utilities;

    protected function setUp(): void
    {
        $this->utilities = new TestableCacheUtilities();
    }

    public function testIsValidCompressionMethod(): void
    {
        $this->assertTrue(CacheUtilities::isValidCompressionMethod(CacheUtilities::COMPRESSION_METHOD_BZIP2));
        $this->assertTrue(CacheUtilities::isValidCompressionMethod(CacheUtilities::COMPRESSION_METHOD_GZIP));
        $this->assertTrue(CacheUtilities::isValidCompressionMethod(CacheUtilities::COMPRESSION_METHOD_ZLIB));
        $this->assertTrue(CacheUtilities::isValidCompressionMethod(CacheUtilities::COMPRESSION_METHOD_NONE));
        $this->assertFalse(CacheUtilities::isValidCompressionMethod('lz4'));
        $this->assertFalse(CacheUtilities::isValidCompressionMethod(''));
    }

    public function testIsValidSerializationMethod(): void
    {
        $this->assertTrue(CacheUtilities::isValidSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_IGBINARY));
        $this->assertTrue(CacheUtilities::isValidSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_PHP));
        $this->assertTrue(CacheUtilities::isValidSerializationMethod(CacheUtilities::SERIALIZATION_METHOD_NONE));
        $this->assertFalse(CacheUtilities::isValidSerializationMethod('json'));
    }

    public function testValidateKeyAcceptsValidKey(): void
    {
        $this->utilities->validate('valid.key_1-2|x');
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidKeyProvider(): array
    {
        return [
            'empty' => [''],
            'brace' => ['a{b'],
            'parenthesis' => ['a(b'],
            'slash' => ['a/b'],
            'backslash' => ['a\\b'],
            'at' => ['a@b'],
            'colon' => ['a:b']
        ];
    }

    /**
     * @dataProvider invalidKeyProvider
     */
    public function testValidateKeyRejectsReservedCharacters(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->utilities->validate($key);
    }

    /**
     * @return array<string, array{string}>
     */
    public function compressionMethodProvider(): array
    {
        return [
            'bzip2' => [CacheUtilities::COMPRESSION_METHOD_BZIP2],
            'gzip' => [CacheUtilities::COMPRESSION_METHOD_GZIP],
            'zlib' => [CacheUtilities::COMPRESSION_METHOD_ZLIB],
            'none' => [CacheUtilities::COMPRESSION_METHOD_NONE]
        ];
    }

    /**
     * @dataProvider compressionMethodProvider
     */
    public function testCompressionRoundTrip(string $method): void
    {

        $value = str_repeat('compressible value ', 200);

        $compressed = $this->utilities->compress($value, $method);

        if ($method === CacheUtilities::COMPRESSION_METHOD_NONE) {
            $this->assertSame($value, $compressed);
        } else {
            $this->assertLessThan(strlen($value), strlen($compressed));
        }

        $this->assertSame($value, $this->utilities->decompress($compressed, $method));

    }

    /**
     * @dataProvider compressionMethodProvider
     */
    public function testDecompressInvalidDataReturnsValueUnchanged(string $method): void
    {
        $this->assertSame('not compressed', $this->utilities->decompress('not compressed', $method));
    }

    public function testCompressConvertsScalarToString(): void
    {
        $this->assertSame('123', $this->utilities->compress(123, CacheUtilities::COMPRESSION_METHOD_NONE));
        $this->assertSame('', $this->utilities->compress(null, CacheUtilities::COMPRESSION_METHOD_NONE));
    }

    public function testStringableValuesAreConverted(): void
    {

        $value = new class {
            public function __toString(): string
            {
                return 'stringable';
            }
        };

        $this->assertSame('stringable', $this->utilities->compress($value, CacheUtilities::COMPRESSION_METHOD_NONE));
        $this->assertSame('stringable', $this->utilities->decompress($value, CacheUtilities::COMPRESSION_METHOD_NONE));
        $this->assertSame('stringable', $this->utilities->serialize($value, CacheUtilities::SERIALIZATION_METHOD_NONE));

    }

    public function testCompressNonScalarThrowsTypeError(): void
    {
        $this->expectException(TypeError::class);
        $this->utilities->compress([], CacheUtilities::COMPRESSION_METHOD_GZIP);
    }

    public function testPhpSerializationRoundTrip(): void
    {

        $value = ['a' => 1, 'b' => [true, null, 1.5]];

        $serialized = $this->utilities->serialize($value, CacheUtilities::SERIALIZATION_METHOD_PHP);

        $this->assertSame($value, $this->utilities->unserialize($serialized, CacheUtilities::SERIALIZATION_METHOD_PHP));

    }

    public function testIgbinarySerializationRoundTrip(): void
    {

        if (!function_exists('igbinary_serialize')) {
            $this->markTestSkipped('igbinary extension is not installed');
        }

        $object = new stdClass();
        $object->name = 'value';

        $serialized = $this->utilities->serialize($object, CacheUtilities::SERIALIZATION_METHOD_IGBINARY);

        $this->assertEquals($object, $this->utilities->unserialize($serialized, CacheUtilities::SERIALIZATION_METHOD_IGBINARY));

    }

    public function testNoSerialization(): void
    {
        $this->assertSame('value', $this->utilities->serialize('value', CacheUtilities::SERIALIZATION_METHOD_NONE));
        $this->assertSame('1', $this->utilities->serialize(1, CacheUtilities::SERIALIZATION_METHOD_NONE));
        $this->assertSame('value', $this->utilities->unserialize('value', CacheUtilities::SERIALIZATION_METHOD_NONE));
    }

    public function testNoSerializationOfNonScalarThrowsTypeError(): void
    {
        $this->expectException(TypeError::class);
        $this->utilities->serialize(['array'], CacheUtilities::SERIALIZATION_METHOD_NONE);
    }

}
