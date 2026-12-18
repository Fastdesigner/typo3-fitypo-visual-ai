<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Psr\Http\Message\UriInterface;

/**
 * The site's work without a cron job. fiCompress looks in regularly through fiCRM, and each
 * finished AI text calls back. The API pulls new analyses independently. Activation starts it.
 */
final readonly class Work
{
    /** New file-size jobs per contact, so a large site is taken on gradually. */
    public const QUEUE_LIMIT = 40;

    public function __construct(
        private Analysis $analysis,
        private Compression $compression,
        private PageMedia $media,
        private ApiClient $api,
        private Heartbeat $heartbeat,
    ) {}

    /** Queues new images of the booked product and reports the backlog; $request resolves relative site bases. */
    public function step(UriInterface $request): void
    {
        $access = $this->api->access();
        $this->api->rememberAccess($access);
        if ($access['status'] !== 'active') {
            return;
        }
        $this->analysis->applyReady();
        $queued = 0;
        foreach ($this->media->imagePages() as $pageId) {
            $page = $this->media->context($pageId, $request);
            if ($page) {
                $queued += $this->compression->ensure($page);
                if ($access['vision']) {
                    $this->analysis->ensure($page);
                }
            }
            if ($queued >= self::QUEUE_LIMIT) {
                break;
            }
        }
        $this->heartbeat->report($access);
    }
}
