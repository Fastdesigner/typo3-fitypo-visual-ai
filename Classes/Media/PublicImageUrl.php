<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Resource\Event\GeneratePublicUrlForResourceEvent;
use TYPO3\CMS\Core\Resource\ProcessedFile;

/**
 * Visitors get the AVIF of each processed image while a frontend page renders. Never in the backend,
 * on the CLI or in the runner bridge, which needs the real source URLs.
 */
final readonly class PublicImageUrl
{
    /** Per PHP request: access, all job mappings, resolved URLs and the discovery count. */
    private \stdClass $state;

    public function __construct(private Compression $compression, private ApiClient $api)
    {
        $this->state = new \stdClass();
    }

    #[AsEventListener(identifier: 'fastdesign/fitypo-public-image-url')]
    public function __invoke(GeneratePublicUrlForResourceEvent $event): void
    {
        $file = $event->getResource();
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$file instanceof ProcessedFile || Environment::isCli() || !$request instanceof ServerRequestInterface
            || !ApplicationType::fromRequest($request)->isFrontend()
            || !($page = $request->getAttribute('frontend.page.information')) || !$event->getStorage()->isPublic()) {
            return;
        }
        try {
            $url = $this->url($file, $page->getId(), $event);
        } catch (\Throwable) {
            // Image optimisation must never break a page; it keeps TYPO3's own file.
            return;
        }
        if ($url !== null) {
            $event->setPublicUrl($url);
        }
    }

    private function url(ProcessedFile $file, int $pageId, GeneratePublicUrlForResourceEvent $event): ?string
    {
        $state = $this->state;
        $state->active ??= $this->api->hasActiveAccess();
        if (!$state->active || !Compression::supportsVariant($file)) {
            return null;
        }
        $key = $file->getOriginalFile()->getUid() . ':' . $file->getUid();
        $state->urls ??= [];
        if (array_key_exists($key, $state->urls)) {
            return $state->urls[$key];
        }
        $state->urls[$key] = null;
        $state->jobs ??= $this->compression->deliveryJobs();
        $job = $state->jobs[$key] ?? null;
        $retry = $job === null || ($job['state'] === 'failed' && (int)$job['changed_at'] <= time() - 86400);
        if (in_array($job['state'] ?? '', ['ready', 'no_savings'], true)) {
            // A processed file can be regenerated with other bytes; only the AVIF of the current bytes fits.
            if (hash_equals($job['source_hash'], $file->getStorage()->hashFile($file, 'sha256'))) {
                if ($job['state'] === 'no_savings') {
                    return null;
                }
                $state->urls[$key] = $this->outputUrl($job, $event);
                // A lost AVIF is made again; one on another storage is simply not delivered.
                $retry = $state->urls[$key] === null && !empty($job['output_missing']);
            } else {
                $retry = true;
            }
        }
        $state->queued ??= 0;
        if ($retry && $state->queued < Work::QUEUE_LIMIT) {
            $this->compression->queueRendered($file, $pageId, $job);
            $state->queued++;
        }
        return $state->urls[$key];
    }

    /**
     * The AVIF's URL in the same unprefixed form the storage driver gives TYPO3's own file, so the
     * frontend's URL prefixer (which runs after this listener) treats both alike.
     */
    private function outputUrl(array $job, GeneratePublicUrlForResourceEvent $event): ?string
    {
        $driver = $event->getDriver();
        if (empty($job['output_uid']) || $job['output_identifier'] === null || !empty($job['output_missing'])
            || (int)$job['output_storage'] !== $event->getStorage()->getUid() || !$driver->fileExists($job['output_identifier'])) {
            return null;
        }
        return $driver->getPublicUrl($job['output_identifier']) ?: null;
    }
}
