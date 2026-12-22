<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;

/**
 * Liest eine JSON-Zeile aus dem Zugriffsprotokoll von Traefik (Felder ClientHost, StartUTC, Duration in Nanosekunden,
 * RequestHost, RequestPath samt Parametern, DownstreamStatus, DownstreamContentSize, entryPointName,
 * request_User-Agent, request_Referer).
 */
final readonly class AccessLogParser
{
    public function __construct(private SettingsRegistry $settings)
    {
    }

    /**
     * @return ParsedAccess|null null für Zeilen, die kein Hörer-Abruf sind: unlesbar, Status außerhalb 2xx,
     *                           Statusseiten und Wiedergabelisten nach stats.ignored_paths
     */
    public function parse(string $line): ?ParsedAccess
    {
        try {
            $row = json_decode($line, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($row)) {
            return null;
        }
        $status = (int) ($row['DownstreamStatus'] ?? 0);
        $ip = $row['ClientHost'] ?? null;
        $start = $row['StartUTC'] ?? null;
        $requestPath = $row['RequestPath'] ?? null;
        if ($status < 200 || $status > 299 || !\is_string($ip) || filter_var($ip, \FILTER_VALIDATE_IP) === false
            || !\is_string($start) || !\is_string($requestPath) || !str_starts_with($requestPath, '/')) {
            return null;
        }
        $startedAt = self::time($start);
        if ($startedAt === null) {
            return null;
        }
        $duration = max(0, (int) ($row['Duration'] ?? 0));
        $endedAt = $startedAt->modify(\sprintf('+%d microseconds', intdiv($duration, 1000)));

        $path = (string) parse_url($requestPath, \PHP_URL_PATH);
        parse_str((string) parse_url($requestPath, \PHP_URL_QUERY), $query);
        $path = '/'.trim(rawurldecode($path), '/');
        if ($this->ignored($path)) {
            return null;
        }
        $host = mb_strtolower(preg_replace('~:\d+$~', '', (string) ($row['RequestHost'] ?? '')) ?? '');
        $port = null;
        if (preg_match('~^legacy-(\d{1,5})$~', (string) ($row['entryPointName'] ?? ''), $m) === 1) {
            $port = (int) $m[1];
        }

        return new ParsedAccess(
            ip: $ip,
            startedAt: $startedAt,
            endedAt: $endedAt,
            host: $host,
            port: $port,
            path: $path,
            query: self::stringQuery($query),
            status: $status,
            bytes: max(0, (int) ($row['DownstreamContentSize'] ?? 0)),
            userAgent: self::text($row['request_User-Agent'] ?? null),
            referer: self::text($row['request_Referer'] ?? null),
        );
    }

    private function ignored(string $path): bool
    {
        $lower = mb_strtolower($path);
        // Der Pfad der Ausweich-Mounts sendet nur Stille für die Überbrückung; ein Abruf dort ist kein Hören.
        foreach ([...$this->settings->list('stats.ignored_paths'), $this->settings->string('encoder.standby_mount_prefix').'/'] as $pattern) {
            $pattern = mb_strtolower($pattern);
            if (str_starts_with($pattern, '*') ? str_ends_with($lower, substr($pattern, 1)) : str_starts_with($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private static function time(string $value): ?\DateTimeImmutable
    {
        // Traefik schreibt Nanosekunden; PHP liest höchstens Mikrosekunden.
        $value = preg_replace('~(\.\d{6})\d+~', '$1', $value) ?? $value;
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param array<mixed> $query
     *
     * @return array<string, string>
     */
    private static function stringQuery(array $query): array
    {
        $result = [];
        foreach ($query as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private static function text(mixed $value): ?string
    {
        if (!\is_string($value) || $value === '' || $value === '-') {
            return null;
        }

        return mb_substr($value, 0, 1000);
    }
}
