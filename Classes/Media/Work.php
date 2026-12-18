<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Psr\Http\Message\UriInterface;

/**
 * The site's work without a cron job. fiCompress looks in regularly through fiCRM, and each
 * finished AI text calls back; both carry the work forward. Activation starts it.
 */
final readonly class Work
{
    /** New file-size jobs per contact, so a large site is taken on gradually. */
    public const QUEUE_LIMIT = 40;
    /** Analyses started per contact; each finished one starts the next. */
    private const STARTS = 2;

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
        // The AI texts follow their daily allowance and never hold back the file sizes.
        $describe = $access['vision'] && $this->analysis->hasRoom();
        foreach ($this->media->imagePages() as $pageId) {
            $page = $this->media->context($pageId, $request);
            if ($page) {
                $queued += $this->compression->ensure($page);
                if ($describe && $this->analysis->ensure($page) > 0) {
                    $describe = $this->analysis->hasRoom();
                }
            }
            if ($queued >= self::QUEUE_LIMIT) {
                break;
            }
        }
        if ($access['vision']) {
            $this->analysis->work(self::STARTS);
        }
        $this->heartbeat->report();
    }

    /** After a finished AI text: write it and start the next queued one. */
    public function continueAnalysis(): void
    {
        if ($this->api->hasActiveAccess()) {
            $this->analysis->applyReady();
            $this->analysis->work(1);
        }
    }
}
