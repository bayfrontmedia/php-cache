# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `[Unreleased]` for upcoming features.
- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [1.1.0] - 2026.12.08

### Added

- Added `allowed_classes` configuration option to `RedisAdapter`
- Added tests and static analysis, run via GitHub Actions
- Added `.gitattributes` file

### Changed

- Refactored `RedisAdapter` to reduce duplication
- `RedisAdapter` now uses `SCAN` batch sizes, deletes keys in batches, and runs all Lua scripts by their SHA1 hash
- `save` and `commit` now check locks and save each item atomically using a Lua script, 
  sending all items to Redis in a single round trip
- `deleteItemsWithTag` now sends all deletions to Redis in a single round trip
- `commit` now returns `false` if any deferred item is locked or could not be saved
- `save` and `saveDeferred` return `false` for items which do not implement `Bayfront\Cache\Interfaces\CacheItemInterface`
- `save` returns `false` instead of throwing a `TypeError` when saving a non-scalar value without serialization
- Updated documentation

### Fixed

- Fixed bug where deferred items were not cleared after `commit`, causing them to be saved again on subsequent commits
- Fixed bug where items with an expiration in the past were saved without an expiration
- Fixed bug where tags could be saved as a JSON object, preventing `deleteTag` from removing them
- Fixed bug where removing all metadata from an item was not saved
- Fixed bug where re-adding a removed tag, or removing an unremovable tag, removed the item from the tag index
- Fixed bug where retrieving an item without metadata could create a metadata key 
  without a TTL and return an unprocessed value
- Fixed bug where `clear` removed keys belonging to other pools whose prefix began with the same characters, 
  or all keys when no prefix was defined
- Fixed bug where glob characters in a prefix were not escaped when using `getItemsWithPrefix` and `deleteItemsWithPrefix`
- Fixed bug where `save` returned `true` if the item value failed to save
- Fixed race condition where an item locked after the lock check, but before saving, could be overwritten
- Fixed bug where an exception thrown while saving an item left the Redis connection in pipeline mode
- Fixed bug where the compression and serialization methods recorded for an item could differ from those actually applied
- Fixed bug where `setMeta` compared values instead of keys, emitting warnings for nested arrays
- Fixed bug where an empty string saved without serialization was not returned by `getItems`
- Fixed missing closing parenthesis in `RedisAdapter` constructor exception messages

### Security

- Added `allowed_classes` configuration option to restrict classes which can be unserialized

## [1.0.1] - 2026.01.24

### Fixed

- Fixed bug in Lua scripts where `igbinary` serialized items may return `false`

## [1.0.0] - 2026.01.13

### Added

- Initial release.