<?php

namespace cache {
    $cache = new \Memcache;
    $cache->connect(getenv('MEMCACHED_HOST') ?: 'localhost', 11211);

    enum Type {
        case OpenAlpr;
        case Platerecognizer;
        case AlprBudgetConsumed;

        case GoogleMaps;
        case Nominatim;
        case MapBox;

        case AppsByPlate;
        case GlobalStats;
        case UserStats;

        case Recydywa;
        case FirebaseKeys;
        case RecydywaStats;

        case Semaphore;

        case Patronite;
        case Subscription;

        case Passkey;

        case Vision;
        case Letter;

        case VehicleInfo;
    }

    function key(Type $type, ?string $key): string {
        // czyszczone po adresie z Patronite, który może różnić się od adresu konta wielkością liter
        if ($type === Type::UserStats) $key = mb_strtolower($key ?? '');
        return $type->name . '-' . ($key ?? '');
    }

    function get(Type $type, ?string $key=""): mixed {
        global $cache;
        return $cache->get(key($type, $key));
    }

    function set(Type $type, ?string $key, mixed $value, int $flag = 0, int $expire = 24 * 60 * 60): void {
        global $cache;
        $cache->set(key($type, $key), $value, $flag, $expire);
    }

    function add(Type $type, ?string $key, mixed $value, int $flag = 0, int $expire = 24 * 60 * 60): bool {
        global $cache;
        return $cache->add(key($type, $key), $value, $flag, $expire);
    }

    function delete(Type $type, ?string $key): void {
        global $cache;
        $cache->delete(key($type, $key));
    }

    function increment(Type $type, ?string $key, int $value = 1): int|false {
        global $cache;
        return $cache->increment(key($type, $key), $value);
    }
}

namespace cache\throttle {
    /**
     * Simple fixed-window counter, e.g. to rate limit unauthenticated
     * endpoints (there is no application-level rate limiting elsewhere).
     * Returns true while the caller is still within budget.
     */
    function attempt(\cache\Type $type, string $bucket, int $max, int $windowSeconds): bool {
        $added = \cache\add($type, $bucket, 0, 0, $windowSeconds);
        $count = $added ? 1 : \cache\increment($type, $bucket);
        return $count !== false && $count <= $max;
    }
}

namespace cache\alpr {
    function get(\cache\Type $type, string $key): mixed {
        $result = \cache\get($type, $key);
        if($result){
            log_debug("get_alpr cache-hit $key");
            unset($result['credits_monthly_used']);
            unset($result['credits_monthly_total']);
            return $result;
        }
        log_debug("get_alpr cache-miss $key");
        return null;
    }

    function set(\cache\Type $type, string $key, $value) {
        // Keyed by image hash and re-read only when the same photo is sent
        // again (PhotoQuota), so 90 days is plenty; "never" filled memcached.
        \cache\set($type, $key, $value, MEMCACHE_COMPRESSED, 90 * 24 * 60 * 60);
    }
}

namespace cache\geo {
    function get(\cache\Type $type, string $key): array|bool {
        $result = \cache\get($type, $key);
        if ($result) log_debug("geo cache-hit $key");
        else log_debug("geo cache-miss $key");
        return $result;
    }

    function set(\cache\Type $type, string $key, array $value): void {
        // Keys are exact coordinates, rarely hit twice; "never" filled memcached.
        \cache\set($type, $key, $value, MEMCACHE_COMPRESSED, 30 * 24 * 60 * 60);
    }
}
