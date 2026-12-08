<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, PSR1.Classes.ClassDeclaration.MissingNamespace, PSR1.Classes.ClassDeclaration.MultipleClasses

require __DIR__ . '/../vendor/autoload.php';
const RUNNING_UNIT_TESTS = true;

if (!class_exists('Redis')) {
    /**
     * @psalm-suppress all
     */
    class Redis
    {
        public const int MULTI = 1;
        public const int PIPELINE = 2;
        public const int OPT_SERIALIZER = 1;
        public const int OPT_PREFIX = 2;
        public const int OPT_READ_TIMEOUT = 3;
        public const int OPT_SCAN = 4;
        public const int SERIALIZER_NONE = 0;

        private bool $connected = false;

        public function isConnected(): bool
        {
            return $this->connected;
        }
        /**
         * @param array<string> $keys
         * @return array<mixed>
         */
        public function mget(array $keys): array
        {
            return [];
        }
        public function multi(int $mode = \Redis::MULTI): bool|\Redis
        {
            return true;
        }
        public function setex(string $key, int $ttl, mixed $value): bool
        {
            return true;
        }
        /**
         * @return array<mixed>|bool|\Redis
         */
        public function exec(): array|bool|\Redis
        {
            return [];
        }
        public function exists(mixed $key, mixed ...$other_keys): bool|int
        {
            return 1;
        }
        public function set(string $key, mixed $value, mixed $options = null): bool|\Redis
        {
            return true;
        }
        public function get(string $key): mixed
        {
            return false;
        }
        public function del(mixed $key, mixed ...$other_keys): int|bool
        {
            return 1;
        }
        public function ping(?string $message = null): bool|string
        {
            return true;
        }
        public function connect(string $host, int $port = 6379, float $timeout = 0.0, mixed $reserved = null, int $retry_interval = 0, float $read_timeout = 0.0): bool
        {
            if ($host === 'dummy-redis-hostname' || $host === 'redis-which-does-not-exist') {
                $this->connected = false;
                return false;
            }
            $this->connected = true;
            return true;
        }
        public function auth(mixed $auth): bool
        {
            return true;
        }
        public function select(int $dbindex): bool
        {
            return true;
        }
        public function close(): bool
        {
            $this->connected = false;
            return true;
        }
        /**
         * @return array<mixed>|bool
         */
        public function info(?string $option = null): array|bool
        {
            return [];
        }
        public function flushall(?bool $async = null): bool
        {
            return true;
        }
        public function flushdb(?bool $async = null): bool
        {
            return true;
        }
        /**
         * @return array<string>
         */
        public function keys(string $pattern): array
        {
            return [];
        }
        public function ttl(string $key): int|bool
        {
            return -1;
        }
        public function expire(string $key, int $ttl): bool
        {
            return true;
        }
        public function decr(string $key, int $by = 1): int|bool|\Redis
        {
            return 1;
        }
        public function decrBy(string $key, int $value): int|bool|\Redis
        {
            return 1;
        }
        public function incr(string $key, int $by = 1): int|bool|\Redis
        {
            return 1;
        }
        public function incrBy(string $key, int $value): int|\Redis
        {
            return 1;
        }
        public function incrByFloat(string $key, float $value): float|bool
        {
            return 1.0;
        }
        public function hGet(string $key, string $hashKey): mixed
        {
            return false;
        }
        public function hSet(string $key, string $hashKey, string $value): int|bool
        {
            return 1;
        }
        /**
         * @return array<string, mixed>|bool
         */
        public function hGetAll(string $key): array|bool
        {
            return [];
        }
        public function hDel(string $key, string $hashKey, string ...$otherHashKeys): int|bool
        {
            return 1;
        }
        public function hIncrBy(string $key, string $hashKey, int $value): int
        {
            return 1;
        }
        public function hIncrByFloat(string $key, string $member, float $value): float
        {
            return 1.0;
        }
        /**
         * @param array<string> $hashKeys
         * @return array<string, mixed>
         */
        public function hMGet(string $key, array $hashKeys): array
        {
            return [];
        }
        /**
         * @param array<string, mixed> $hashKeys
         */
        public function hMSet(string $key, array $hashKeys): bool
        {
            return true;
        }
        public function lPush(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function rPush(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function lPop(string $key): mixed
        {
            return false;
        }
        public function rPop(string $key): mixed
        {
            return false;
        }
        public function lLen(string $key): int|bool
        {
            return 0;
        }
        /**
         * @return array<mixed>|bool
         */
        public function lRange(string $key, int $start, int $end): array|bool
        {
            return [];
        }
        public function sAdd(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function sRem(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        /**
         * @return array<mixed>
         */
        public function sMembers(string $key): array
        {
            return [];
        }
        public function sIsMember(string $key, mixed $value): bool
        {
            return false;
        }
        public function sCard(string $key): int|bool|\Redis
        {
            return 1;
        }
        public function zAdd(string $key, mixed ...$options): int|bool
        {
            return 1;
        }
        /**
         * @return array<mixed>|bool
         */
        public function zRange(string $key, mixed $start, mixed $end, mixed $options = null): array|bool
        {
            return [];
        }
        public function zRem(string $key, mixed ...$members): int|bool
        {
            return 1;
        }
        public function zScore(string $key, mixed $member): float|bool
        {
            return 0.0;
        }
        public function publish(string $channel, string $message): int
        {
            return 1;
        }
        public function pipeline(): mixed
        {
            return $this;
        }
        public function setOption(int $option, mixed $value): bool
        {
            return true;
        }
        public function getOption(int $option): mixed
        {
            return 0;
        }
    }
}

if (!class_exists('Redis')) {
    class Redis
    {
        public const int MULTI = 1;
        public const int PIPELINE = 2;
        public const int OPT_SERIALIZER = 1;
        public const int OPT_PREFIX = 2;
        public const int OPT_READ_TIMEOUT = 3;
        public const int OPT_SCAN = 4;
        public const int SERIALIZER_NONE = 0;

        private bool $connected = false;

        public function isConnected(): bool
        {
            return $this->connected;
        }
        /**
         * @param array<string> $keys
         * @return array<mixed>
         */
        public function mget(array $keys): array
        {
            return [];
        }
        public function multi(int $mode = \Redis::MULTI): bool|\Redis
        {
            return true;
        }
        public function setex(string $key, int $ttl, mixed $value): bool
        {
            return true;
        }
        /**
         * @return array<mixed>|bool|\Redis
         */
        public function exec(): array|bool|\Redis
        {
            return [];
        }
        public function exists(mixed $key, mixed ...$other_keys): bool|int
        {
            return 1;
        }
        public function set(string $key, mixed $value, mixed $options = null): bool|\Redis
        {
            return true;
        }
        public function get(string $key): mixed
        {
            return false;
        }
        public function del(mixed $key, mixed ...$other_keys): int|bool
        {
            return 1;
        }
        public function ping(?string $message = null): bool|string
        {
            return true;
        }
        public function connect(string $host, int $port = 6379, float $timeout = 0.0, mixed $reserved = null, int $retry_interval = 0, float $read_timeout = 0.0): bool
        {
            if ($host === 'dummy-redis-hostname' || $host === 'redis-which-does-not-exist') {
                $this->connected = false;
                return false;
            }
            $this->connected = true;
            return true;
        }
        public function auth(mixed $auth): bool
        {
            return true;
        }
        public function select(int $dbindex): bool
        {
            return true;
        }
        public function close(): bool
        {
            $this->connected = false;
            return true;
        }
        /**
         * @return array<mixed>|bool
         */
        public function info(?string $option = null): array|bool
        {
            return [];
        }
        public function flushall(?bool $async = null): bool
        {
            return true;
        }
        public function flushdb(?bool $async = null): bool
        {
            return true;
        }
        /**
         * @return array<string>
         */
        public function keys(string $pattern): array
        {
            return [];
        }
        public function ttl(string $key): int|bool
        {
            return -1;
        }
        public function expire(string $key, int $ttl): bool
        {
            return true;
        }
        public function decr(string $key, int $by = 1): int|bool|\Redis
        {
            return 1;
        }
        public function decrBy(string $key, int $value): int|bool|\Redis
        {
            return 1;
        }
        public function incr(string $key, int $by = 1): int|bool|\Redis
        {
            return 1;
        }
        public function incrBy(string $key, int $value): int|\Redis
        {
            return 1;
        }
        public function incrByFloat(string $key, float $value): float|bool
        {
            return 1.0;
        }
        public function hGet(string $key, string $hashKey): mixed
        {
            return false;
        }
        public function hSet(string $key, string $hashKey, string $value): int|bool
        {
            return 1;
        }
        /**
         * @return array<string, mixed>|bool
         */
        public function hGetAll(string $key): array|bool
        {
            return [];
        }
        public function hDel(string $key, string $hashKey, string ...$otherHashKeys): int|bool
        {
            return 1;
        }
        public function hIncrBy(string $key, string $hashKey, int $value): int
        {
            return 1;
        }
        public function hIncrByFloat(string $key, string $member, float $value): float
        {
            return 1.0;
        }
        /**
         * @param array<string> $hashKeys
         * @return array<string, mixed>
         */
        public function hMGet(string $key, array $hashKeys): array
        {
            return [];
        }
        /**
         * @param array<string, mixed> $hashKeys
         */
        public function hMSet(string $key, array $hashKeys): bool
        {
            return true;
        }
        public function lPush(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function rPush(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function lPop(string $key): mixed
        {
            return false;
        }
        public function rPop(string $key): mixed
        {
            return false;
        }
        public function lLen(string $key): int|bool
        {
            return 0;
        }
        /**
         * @return array<mixed>|bool
         */
        public function lRange(string $key, int $start, int $end): array|bool
        {
            return [];
        }
        public function sAdd(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        public function sRem(string $key, mixed ...$values): int|bool
        {
            return 1;
        }
        /**
         * @return array<mixed>
         */
        public function sMembers(string $key): array
        {
            return [];
        }
        public function sIsMember(string $key, mixed $value): bool
        {
            return false;
        }
        public function sCard(string $key): int|bool|\Redis
        {
            return 1;
        }
        public function zAdd(string $key, mixed ...$options): int|bool
        {
            return 1;
        }
        /**
         * @return array<mixed>|bool
         */
        public function zRange(string $key, mixed $start, mixed $end, mixed $options = null): array|bool
        {
            return [];
        }
        public function zRem(string $key, mixed ...$members): int|bool
        {
            return 1;
        }
        public function zScore(string $key, mixed $member): float|bool
        {
            return 0.0;
        }
        public function publish(string $channel, string $message): int
        {
            return 1;
        }
        public function pipeline(): mixed
        {
            return $this;
        }
        public function setOption(int $option, mixed $value): bool
        {
            return true;
        }
        public function getOption(int $option): mixed
        {
            return 0;
        }
    }
}
