<?php

declare(strict_types=1);

namespace App\Accounts\Application;

use App\Settings\Application\SettingsRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * Begrenzt fehlgeschlagene Anmeldungen je Adresse. Grenze und Zeitfenster kommen aus den Einstellungen.
 */
final readonly class LoginThrottle
{
    public function __construct(
        private SettingsRegistry $settings,
        private CacheItemPoolInterface $cacheApp,
    ) {
    }

    public function isBlocked(string $key): bool
    {
        return $this->limiter($key)->consume(0)->getRemainingTokens() <= 0;
    }

    public function recordFailure(string $key): void
    {
        $this->limiter($key)->consume(1);
    }

    public function clear(string $key): void
    {
        $this->limiter($key)->reset();
    }

    public function windowMinutes(): int
    {
        return $this->settings->int('auth.login_window_minutes');
    }

    private function limiter(string $key): LimiterInterface
    {
        $limit = $this->settings->int('auth.login_attempts');
        $window = $this->settings->int('auth.login_window_minutes');
        $factory = new RateLimiterFactory([
            'id' => sprintf('login_%d_%d', $limit, $window),
            'policy' => 'sliding_window',
            'limit' => $limit,
            'interval' => $window.' minutes',
        ], new CacheStorage($this->cacheApp));

        return $factory->create(hash('sha256', $key));
    }
}
