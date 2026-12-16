<?php

declare(strict_types=1);

namespace App\Tests\Live;

use App\Live\Application\ListenerSampler;
use App\Live\Infrastructure\PollLiveHandler;
use App\Live\Infrastructure\PollLiveMessage;
use App\Settings\Application\SettingsRegistry;

final class PollLiveHandlerTest extends LiveTestCase
{
    public function testPollFollowsIntervalSetting(): void
    {
        /** @var SettingsRegistry $settings */
        $settings = $this->service(SettingsRegistry::class);
        $settings->set('live.poll_interval_seconds', 30, null);
        $poller = $this->poller(array_fill(0, 5, '{"icestats":{}}'));
        $handler = new PollLiveHandler($poller, new ListenerSampler($this->em(), $poller, $settings, $this->clock), $settings, $this->cache(), $this->clock);

        self::assertTrue($handler(new PollLiveMessage()));
        $this->clock->sleep(10);
        self::assertFalse($handler(new PollLiveMessage()), 'Vor Ablauf von 30 Sekunden wird nicht abgefragt.');
        $this->clock->sleep(20);
        self::assertTrue($handler(new PollLiveMessage()));

        $settings->set('live.poll_interval_seconds', 4, null);
        $this->clock->sleep(4);
        self::assertTrue($handler(new PollLiveMessage()), 'Ein kürzerer Abstand wirkt beim nächsten Takt.');
    }
}
