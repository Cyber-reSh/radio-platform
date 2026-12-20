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

    /** $setting nennt die Einstellung mit der Höchstzahl; 0 schaltet die Sperre ab. */
    public function isBlocked(string $key, string $setting = 'auth.login_attempts'): bool
    {
        return $this->settings->int($setting) > 0 && $this->limiter($key, $setting)->consume(0)->getRemainingTokens() <= 0;
    }

    public function recordFailure(string $key, string $setting = 'auth.login_attempts'): void
    {
        if ($this->settings->int($setting) > 0) {
            $this->limiter($key, $setting)->consume(1);
        }
    }

    public function clear(string $key, string $setting = 'auth.login_attempts'): void
    {
        if ($this->settings->int($setting) > 0) {
            $this->limiter($key, $setting)->reset();
        }
    }

    public function windowMinutes(): int
    {
        return $this->settings->int('auth.login_window_minutes');
    }

    private function limiter(string $key, string $setting): LimiterInterface
    {
        $limit = $this->settings->int($setting);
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
