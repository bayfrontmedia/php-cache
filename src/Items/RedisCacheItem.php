<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

/** @noinspection PhpUnused */

namespace Bayfront\Cache\Items;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\Cache\Interfaces\CacheItemInterface;
use Bayfront\Cache\Utilities\CacheUtilities;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

class RedisCacheItem implements CacheItemInterface
{

    private string $key; // Non-prefixed key
    private mixed $value;
    private bool $is_hit;
    private ?int $expiration;
    /** @var array<string> */
    private array $tags;
    /** @var array<mixed> */
    private array $meta;
    private int $hits;
    private ?int $created_at;
    private ?int $last_updated;
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param string $key
     * @param mixed $value
     * @param bool $is_hit
     * @param false|array<string, mixed> $meta
     */
    public function __construct(string $key, mixed $value = null, bool $is_hit = false, false|array $meta = false)
    {
        $this->key = $key;
        $this->value = $value;
        $this->is_hit = $is_hit;

        if (is_array($meta)) {

            // Redis hash fields with null values return as empty string
            $this->expiration = $this->toNullableInt(Arr::get($meta, 'expires_at'));
            $this->tags = array_values(array_map('strval', array_filter($this->decodeJsonArray(Arr::get($meta, 'tags')), 'is_scalar')));
            $this->meta = $this->decodeJsonArray(Arr::get($meta, 'meta'));
            $this->hits = (int)$this->toNullableInt(Arr::get($meta, 'hits', 0));
            $this->created_at = $this->toNullableInt(Arr::get($meta, 'created_at'));
            $this->last_updated = $this->toNullableInt(Arr::get($meta, 'last_updated'));

            $config = $meta['config'] ?? [];

            if (is_string($config)) {
                $config = $this->decodeJsonArray($config);
            }

            $this->config = is_array($config) ? $config : [];
            return;

        }

        $this->expiration = null;
        $this->tags = [];
        $this->meta = [];
        $this->hits = 0;
        $this->created_at = null;
        $this->last_updated = null;
        $this->config = [];

    }

    /**
     * Convert a value returned from Redis to an integer, or null if not numeric.
     *
     * @param mixed $value
     * @return int|null
     */
    private function toNullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int)$value : null;
    }

    /**
     * Decode a JSON string to an array, or return an empty array if invalid.
     *
     * @param mixed $value
     * @return array<mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {

        if (!is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];

    }

    /**
     * Remove values from an array using loose comparison (as in_array does).
     *
     * Unlike array_diff, values are never converted to strings, so this never throws or emits warnings.
     *
     * @template T
     * @param array<T> $values
     * @param array<mixed> $remove
     * @return list<T>
     */
    private function withoutValues(array $values, array $remove): array
    {
        return array_values(array_filter($values, fn(mixed $value): bool => !in_array($value, $remove)));
    }

    /**
     * @inheritDoc
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * @inheritDoc
     */
    public function get(): mixed
    {
        return $this->value;
    }

    /**
     * @inheritDoc
     */
    public function isHit(): bool
    {
        return $this->is_hit;
    }

    /**
     * @inheritDoc
     */
    public function set(mixed $value): static
    {
        $this->value = $value;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function expiresAt(?DateTimeInterface $expiration): static
    {

        if ($expiration instanceof DateTimeInterface) {
            $this->expiration = $expiration->getTimestamp();
        } else {
            $this->expiration = null;
        }

        return $this;

    }

    /**
     * @inheritDoc
     */
    public function expiresAfter(DateInterval|int|null $time): static
    {

        if ($time instanceof DateInterval) {

            $base_date = new DateTimeImmutable();
            $exp_date = $base_date->add($time);
            $this->expiration = $exp_date->getTimestamp();

        } else if (is_int($time)) {
            $this->expiration = time() + $time;
        } else {
            $this->expiration = null;
        }

        return $this;

    }

    /**
     * @inheritDoc
     */
    public function hasExpiration(): bool
    {
        return is_int($this->expiration);
    }

    /**
     * @inheritDoc
     */
    public function getExpirationTimestamp(): ?int
    {
        return $this->expiration;
    }

    /**
     * @inheritDoc
     */
    public function getTimeUntilExpiration(): ?int
    {

        if (!is_int($this->expiration)) {
            return null;
        }

        return max(0, $this->expiration - time());

    }

    /** @var array<string> */
    private array $removed_tags = [];

    /**
     * @inheritDoc
     */
    public function setTags(array $tags): static
    {
        $removed = array_unique(array_merge($this->removed_tags, array_diff($this->tags, $tags)));
        $this->removed_tags = $this->withoutValues($removed, $tags); // Tags set again are no longer removed
        $this->tags = $tags;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function addTags(array $tags): static
    {

        foreach ($tags as $tag) {
            if (!in_array($tag, $this->tags)) {
                $this->tags[] = $tag;
            }
        }

        $this->removed_tags = $this->withoutValues($this->removed_tags, $tags); // Tags added again are no longer removed

        return $this;

    }

    /**
     * @inheritDoc
     */
    public function removeTags(array $tags): static
    {
        $this->removed_tags = array_values(array_unique(array_merge($this->removed_tags, $tags)));
        $this->tags = Arr::exceptValues($this->tags, $tags);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getRemovedTags(): array
    {
        return $this->removed_tags;
    }

    /**
     * @inheritDoc
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * @inheritDoc
     */
    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->tags);
    }

    /**
     * @inheritDoc
     */
    public function hasAnyTags(array $tags): bool
    {
        return Arr::hasAnyValues($this->tags, $tags);
    }

    /**
     * @inheritDoc
     */
    public function hasAllTags(array $tags): bool
    {
        return Arr::hasAllValues($this->tags, $tags);
    }

    /** @var array<string> */
    private array $removed_meta = [];

    /**
     * @inheritDoc
     */
    public function setMeta(array $meta): static
    {
        $this->removed_meta = array_values(array_unique(array_merge($this->removed_meta, array_map('strval', array_keys(array_diff_key($this->meta, $meta))))));
        $this->meta = $meta;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function addMeta(array $meta): static
    {
        $this->meta = array_merge($this->meta, $meta);
        return $this;

    }

    /**
     * @inheritDoc
     */
    public function removeMeta(array $keys): static
    {
        $this->removed_meta = array_values(array_unique(array_merge($this->removed_meta, $keys)));
        $this->meta = Arr::except($this->meta, $keys);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getRemovedMetaKeys(): array
    {
        return $this->removed_meta;
    }

    /**
     * @inheritDoc
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @inheritDoc
     */
    public function getMetaValue(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->meta, $key, $default);
    }

    /**
     * @inheritDoc
     */
    public function hasMeta(string $key): bool
    {
        return array_key_exists($key, $this->meta);
    }

    /**
     * @inheritDoc
     */
    public function getHits(): int
    {
        return $this->hits;
    }

    /**
     * @inheritDoc
     */
    public function getCreatedAt(): ?int
    {
        return $this->created_at;
    }

    /**
     * @inheritDoc
     */
    public function getLastUpdated(): ?int
    {
        return $this->last_updated;
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @inheritDoc
     */
    public function setCompressionMethod(string $method): static
    {

        if (CacheUtilities::isValidCompressionMethod($method)) {
            $this->config['compression'] = $method;
        }

        return $this;

    }

    /**
     * @inheritDoc
     */
    public function getCompressionMethod(): ?string
    {
        $method = $this->config['compression'] ?? null;
        return is_string($method) ? $method : null;
    }

    /**
     * @inheritDoc
     */
    public function setSerializationMethod(string $method): static
    {

        if (CacheUtilities::isValidSerializationMethod($method)) {
            $this->config['serialization'] = $method;
        }

        return $this;

    }

    /**
     * @inheritDoc
     */
    public function getSerializationMethod(): ?string
    {
        $method = $this->config['serialization'] ?? null;
        return is_string($method) ? $method : null;
    }

}