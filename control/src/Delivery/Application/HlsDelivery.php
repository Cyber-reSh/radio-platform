<?php

declare(strict_types=1);

namespace App\Delivery\Application;

use App\Shared\Application\PlatformConfig;
use App\Stations\Domain\Station;

/**
 * HLS aus Sicht von control: ob die Plattform es ausliefern kann und unter welcher Adresse die Hauptliste eines
 * Senders steht. Ausliefern kann sie es, sobald der Schlüssel für die Links gesetzt ist; derselbe Schlüssel gilt
 * beim Verteiler und auf den Edge-Servern.
 */
final readonly class HlsDelivery
{
    /** Pfad der Hauptliste auf der Hörer-Adresse, wie der Verteiler ihn beantwortet. */
    public const MASTER_PATH = 'hls/live.m3u8';

    public function __construct(private PlatformConfig $platform, private string $hlsSigningKey)
    {
    }

    public function available(): bool
    {
        return trim($this->hlsSigningKey) !== '';
    }

    public function masterUrl(Station $station): string
    {
        return $this->platform->outStreamUrl($station->slug(), self::MASTER_PATH);
    }
}
