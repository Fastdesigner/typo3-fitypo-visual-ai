<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

/**
 * Reports the fiCompress queue to the fiCMS API in the heartbeat format of a fiCMS installation,
 * so the fiCompress runner selects this site like any other with an open media backlog.
 * It is sent on every contact from fiCompress. TYPO3 runs no cron for fiTypo, so the report
 * asks to be woken: once it is older than the API's refresh interval, fiCompress looks in again.
 */
final readonly class Heartbeat
{
    public function __construct(private Compression $compression, private ApiClient $api) {}

    public function report(): void
    {
        $this->api->heartbeat(['metering' => ['v' => 1, 'data' => ['media' => [
            'unit' => 'image', 'wake' => true, 'done' => $this->compression->done(), 'demand' => $this->compression->demand(),
        ]]]]);
    }
}
