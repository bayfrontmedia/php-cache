<?php

namespace Bayfront\Cache\Utilities;

use Bayfront\Cache\Exceptions\InvalidArgumentException;
use Stringable;
use TypeError;

abstract class CacheUtilities
{

    /**
     * Ensure key adheres to PSR-6.
     *
     * @param string $key
     * @return void
     * @throws InvalidArgumentException
     */
    protected function validateKey(string $key): void
    {
        if ($key === '' || preg_match('/[{}()\/\\\\@:]/', $key)) {
            throw new InvalidArgumentException('Invalid key (' . $key . ')');
        }
    }

    public const COMPRESSION_METHOD_BZIP2 = 'bzip2';
    public const COMPRESSION_METHOD_GZIP = 'gzip';
    public const COMPRESSION_METHOD_ZLIB = 'zlib';
    public const COMPRESSION_METHOD_NONE = 'none';
    public const SERIALIZATION_METHOD_IGBINARY = 'ig';
    public const SERIALIZATION_METHOD_PHP = 'php';
    public const SERIALIZATION_METHOD_NONE = 'none';

    /**
     * Is method a valid compression method?
     *
     * @param string $method
     * @return bool
     */
    public static function isValidCompressionMethod(string $method): bool
    {
        return in_array($method, [
            self::COMPRESSION_METHOD_BZIP2,
            self::COMPRESSION_METHOD_GZIP,
            self::COMPRESSION_METHOD_ZLIB,
            self::COMPRESSION_METHOD_NONE
        ], true);
    }

    /**
     * Convert a scalar value to a string, as PHP would when passing it to a string parameter.
     *
     * Scalar and Stringable values are converted. Other values throw a TypeError,
     * matching the behavior of passing them to a string parameter.
     *
     * @param mixed $value
     * @param bool $null_as_empty (Treat null as an empty string, as PHP's built-in functions do)
     * @return string
     * @throws TypeError
     */
    private static function toStringValue(mixed $value, bool $null_as_empty = false): string
    {

        if (is_string($value)) {
            return $value;
        }

        if ($value === null && $null_as_empty) {
            return '';
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string)$value;
        }

        throw new TypeError('Value must be of type string, ' . get_debug_type($value) . ' given');

    }

    /**
     * Get compressed value.
     *
     * If the compression method is unavailable or fails, the value is returned uncompressed.
     *
     * @param mixed $value
     * @param string $method
     * @return string
     */
    protected function compressValue(mixed $value, string $method): string
    {

        $value = self::toStringValue($value, true);

        $result = false;

        if ($method === self::COMPRESSION_METHOD_BZIP2 && function_exists('bzcompress')) {
            $result = bzcompress($value);
        } else if ($method === self::COMPRESSION_METHOD_GZIP && function_exists('gzencode')) {
            $result = gzencode($value);
        } else if ($method === self::COMPRESSION_METHOD_ZLIB && function_exists('gzcompress')) {
            $result = gzcompress($value);
        }

        return is_string($result) ? $result : $value;

    }

    /**
     * Get decompressed value.
     *
     * If the compression method is unavailable or fails, the value is returned unchanged.
     *
     * @param mixed $value
     * @param string $method
     * @return string
     */
    protected function decompressValue(mixed $value, string $method): string
    {

        $value = self::toStringValue($value, true);

        $result = false;

        if ($method === self::COMPRESSION_METHOD_BZIP2 && function_exists('bzdecompress')) {
            $result = bzdecompress($value);
        } else if ($method === self::COMPRESSION_METHOD_GZIP && function_exists('gzdecode')) {
            $result = @gzdecode($value); // Suppress warning on invalid data
        } else if ($method === self::COMPRESSION_METHOD_ZLIB && function_exists('gzuncompress')) {
            $result = @gzuncompress($value); // Suppress warning on invalid data
        }

        return is_string($result) ? $result : $value;

    }

    /**
     * Is method a valid serialization method?
     *
     * @param string $method
     * @return bool
     */
    public static function isValidSerializationMethod(string $method): bool
    {
        return in_array($method, [
            self::SERIALIZATION_METHOD_IGBINARY,
            self::SERIALIZATION_METHOD_PHP,
            self::SERIALIZATION_METHOD_NONE
        ], true);
    }

    /**
     * Get serialized value.
     *
     * If igbinary is unavailable, or the method is "none", the value is returned as a string.
     *
     * @param mixed $value
     * @param string $method
     * @return string
     */
    protected function serializeValue(mixed $value, string $method): string
    {

        if ($method === self::SERIALIZATION_METHOD_IGBINARY) {

            if (function_exists('igbinary_serialize')) {

                $result = igbinary_serialize($value);

                if (is_string($result)) {
                    return $result;
                }

            }

        } else if ($method === self::SERIALIZATION_METHOD_PHP) {
            return serialize($value);
        }

        return self::toStringValue($value);

    }

    /**
     * Get unserialized value.
     *
     * @param string $value
     * @param string $method
     * @return mixed
     */
    protected function unserializeValue(string $value, string $method): mixed
    {

        if ($method === self::SERIALIZATION_METHOD_IGBINARY) {

            if (function_exists('igbinary_unserialize')) {

                $result = igbinary_unserialize($value);

                if ($result !== false) {
                    return $result;
                }

            }

        } else if ($method === self::SERIALIZATION_METHOD_PHP) {
            return unserialize($value);
        }

        return $value;

    }

}
