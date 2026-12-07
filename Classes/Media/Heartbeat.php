<?php

declare(strict_types=1);

namespace Fastdesign\FicmsMedia\Media;

use TYPO3\CMS\Core\Registry;

/**
 * Reports the fiCompress queue to the fiCMS API in the heartbeat format of a fiCMS installation,
 * so the fiCompress runner selects this site like any other with an open media backlog.
 */
final readonly class Heartbeat
{
    /** A changed queue is reported at once, an unchanged one every six hours like fiCMS' site sync. */
    private const INTERVAL = 21600;

    public function __construct(private Compression $compression, private ApiClient $api, private Registry $registry) {}

    public function report(): void
    {
        $media = ['unit' => 'image', 'done' => $this->compression->done(), 'demand' => $this->compression->demand()];
        $hash = hash('xxh3', json_encode($media, JSON_THROW_ON_ERROR));
        $last = (array)$this->registry->get('ficms_media', 'heartbeat', []);
        if (($last['hash'] ?? '') === $hash && ($last['time'] ?? 0) > time() - self::INTERVAL) {
            return;
        }
        if ($this->api->heartbeat(['metering' => ['v' => 1, 'data' => ['media' => $media]]])) {
            $this->registry->set('ficms_media', 'heartbeat', ['hash' => $hash, 'time' => time()]);
        }
    }
}
