## PHP-Cache

A PSR-6 cache implementation which supports tags, metadata, hit counters, locking, and more.

- [License](#license)
- [Author](#author)
- [Requirements](#requirements)
- [Installation](#installation)
- [Tests](#tests)
- [Documentation](#documentation)

## License

This project is open source and available under the [MIT License](LICENSE).

## Author

<img src="https://cdn1.onbayfront.com/bfm/brand/bfm-logo.svg" alt="Bayfront Media" width="250" />

- [Bayfront Media homepage](https://www.bayfrontmedia.com?utm_source=github&amp;utm_medium=direct)
- [Bayfront Media GitHub](https://github.com/bayfrontmedia)

## Requirements

* PHP >= 8.0
* PHP extension: Redis

## Installation

```
composer require bayfrontmedia/php-cache
```

## Tests

```shell
composer install
composer test
composer analyse
```

Tests for the `RedisAdapter` require a Redis server at `127.0.0.1:6379` and are skipped if unavailable.
Use the `REDIS_HOST` and `REDIS_PORT` environment variables to define a different server.

## Documentation

See [documentation](docs/README.md).