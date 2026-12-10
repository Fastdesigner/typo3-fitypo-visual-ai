<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use RuntimeException;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ProcessedFileRepository;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;

final readonly class Compression
{
    private const TABLE = 'tx_fitypo_compress';
    /** A page whose images have no variant yet is re-rendered at most this often, so its variants are found. */
    private const DISCOVERY_INTERVAL = 7 * 86400;
    public const MAX_BYTES = 10_000_000;

    public function __construct(
        private ConnectionPool $database,
        private StorageRepository $storage,
        private ProcessedFileRepository $processed,
        private CacheManager $cache,
        private Registry $registry,
        private Scope $scope,
        private ResourceFactory $files,
    ) {}

    /**
     * Variants are found while TYPO3 renders a page. A cached page whose images have none yet is
     * refreshed, at most once per interval, so its next visit finds them. Returns 1 for a refreshed page.
     */
    public function ensure(array $page): int
    {
        if (!$this->scope->allowsPage((int)$page['id'])) {
            return 0;
        }
        $files = [];
        foreach ($page['references'] as $reference) {
            if ($reference['canCompress']) {
                $files[$reference['fileId']] = true;
            }
        }
        if ($files === []) {
            return 0;
        }
        $known = $this->db()->executeQuery(
            'SELECT DISTINCT source_uid FROM ' . self::TABLE . ' WHERE processed_uid > 0 AND source_uid IN (?) AND ' . $this->scope->pageCondition('page_uid'),
            [array_keys($files)], [ArrayParameterType::INTEGER],
        )->fetchFirstColumn();
        $refreshed = $this->registry->get('fitypo', 'discovery', []);
        if (count($known) >= count($files) || ($refreshed[$page['id']] ?? 0) > time() - self::DISCOVERY_INTERVAL) {
            return 0;
        }
        $refreshed[$page['id']] = time();
        $this->registry->set('fitypo', 'discovery', array_filter($refreshed, static fn (int $time): bool => $time > time() - self::DISCOVERY_INTERVAL));
        $this->cache->flushCachesInGroupByTags('pages', ['pageId_' . $page['id']]);
        return 1;
    }

    /** Newest mapping of a variant inside the current page scope. */
    public function currentJobs(): string
    {
        return 'SELECT MAX(j.uid) FROM ' . self::TABLE . ' j WHERE j.processed_uid > 0'
            . ' AND EXISTS (SELECT 1 FROM sys_file_processedfile p WHERE p.uid = j.processed_uid AND p.original = j.source_uid)'
            . ' AND ' . $this->scope->pageCondition('j.page_uid') . ' GROUP BY j.source_uid, j.processed_uid';
    }

    /** Current variant jobs, aggregated for each original. */
    public function forFiles(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $jobs = $this->db()->executeQuery(
            "SELECT source_uid, CASE WHEN SUM(CASE WHEN state IN ('queued', 'running') THEN 1 ELSE 0 END) > 0 THEN 'queued'"
            . " WHEN SUM(CASE WHEN state = 'ready' THEN 1 ELSE 0 END) > 0 THEN 'ready'"
            . " WHEN SUM(CASE WHEN state = 'failed' THEN 1 ELSE 0 END) > 0 THEN 'failed' ELSE 'no_savings' END AS state,"
            . " SUM(CASE WHEN state = 'ready' THEN source_size ELSE 0 END) AS source_size,"
            . " SUM(CASE WHEN state = 'ready' THEN output_size ELSE 0 END) AS output_size, MAX(changed_at) AS changed_at"
            . ' FROM ' . self::TABLE . ' WHERE uid IN (' . $this->currentJobs() . ') AND source_uid IN (?) GROUP BY source_uid',
            [array_map('intval', $files)], [ArrayParameterType::INTEGER],
        )->fetchAllAssociative();
        return array_column(array_map(static fn (array $job): array => [
            'state' => $job['state'], 'source_uid' => (int)$job['source_uid'], 'source_size' => (int)$job['source_size'],
            'output_size' => (int)$job['output_size'], 'changed_at' => (int)$job['changed_at'],
        ], $jobs), null, 'source_uid');
    }

    /** One read for all URL mappings, including FAL data to avoid an output lookup per image. */
    public function deliveryJobs(): array
    {
        $rows = $this->db()->executeQuery(
            'SELECT j.*, f.storage AS output_storage, f.identifier AS output_identifier, f.name AS output_name, f.missing AS output_missing'
            . ' FROM ' . self::TABLE . ' j LEFT JOIN sys_file f ON f.uid = j.output_uid'
            . ' WHERE j.uid IN (' . $this->currentJobs() . ')',
        )->fetchAllAssociative();
        $jobs = [];
        foreach ($rows as $row) {
            $jobs[$row['source_uid'] . ':' . $row['processed_uid']] = $row;
        }
        return $jobs;
    }

    /** Discover a variant or retry a stale mapping. The worker reads and hashes the bytes later. */
    public function queueRendered(ProcessedFile $file, int $pageId, ?array $job): void
    {
        if (!$this->scope->allowsPage($pageId)) {
            return;
        }
        if ($job === null) {
            try {
                $this->db()->insert(self::TABLE, [
                    'page_uid' => $pageId, 'source_uid' => $file->getOriginalFile()->getUid(), 'processed_uid' => $file->getUid(),
                    'source_hash' => self::unhashed($file->getUid()), 'changed_at' => time(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // A parallel rendering of this page discovered the variant first.
            }
            return;
        }
        $this->db()->update(self::TABLE, [
            'state' => 'queued', 'source_hash' => self::unhashed((int)$job['processed_uid']), 'source_size' => 0, 'output_uid' => 0, 'output_size' => 0, 'changed_at' => time(),
        ], ['uid' => $job['uid'], 'state' => $job['state'], 'source_hash' => $job['source_hash']]);
    }

    /** Distinct per variant until the worker hashes the bytes, so variants of one image never collide on a unique key. */
    private static function unhashed(int $processedUid): string
    {
        return 'pending-' . $processedUid;
    }

    public static function supportsVariant(ProcessedFile $file): bool
    {
        return $file->getUid() > 0 && !self::isSocialImage($file) && $file->getTaskIdentifier() === 'Image.CropScaleMask' && !$file->usesOriginalFile()
            && $file->getOriginalFile()->getUid() > 0 && self::supports($file->getOriginalFile()) && $file->getOriginalFile()->getStorage()->isPublic()
            && $file->getStorage()->isPublic() && $file->exists();
    }

    /**
     * EXT:seo processes og:image and twitter:image with exactly crop + maxWidth 2000. Link previews on
     * social networks and in messengers cannot show AVIF, so these keep TYPO3's own file.
     */
    private static function isSocialImage(ProcessedFile $file): bool
    {
        $configuration = $file->getProcessingConfiguration();
        unset($configuration['crop']);
        return $configuration === ['maxWidth' => 2000];
    }

    public static function supports(File $file): bool
    {
        return !$file->isMissing() && $file->getSize() <= self::MAX_BYTES
            && in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'webp', 'avif'], true);
    }

    /** Output specification; a change makes the runner's earlier results stale. */
    public const TYPES_HASH = 'typo3-avif-original-v1';

    /** Images still waiting for fiCompress, as fiCMS reports them in its heartbeat. */
    public function demand(): array
    {
        $row = $this->db()->executeQuery(
            'SELECT COUNT(*) AS open, MIN(changed_at) AS oldest FROM ' . self::TABLE . ' WHERE uid IN (' . $this->currentJobs() . ') AND state = ? AND processed_uid > 0', ['queued'],
        )->fetchAssociative();
        $oldest = (int)($row['oldest'] ?? 0);
        return ['open' => (int)$row['open'], 'oldest' => $oldest > 0 ? min(self::day(time()), self::day($oldest)) : null];
    }

    /** Optimised images per completed day since the first job, at most 61 days back, without gaps. */
    public function done(): array
    {
        $db = $this->db();
        $first = (int)$db->executeQuery('SELECT MIN(changed_at) FROM ' . self::TABLE . ' WHERE ' . $this->scope->pageCondition('page_uid'))->fetchOne();
        if ($first === 0) {
            return [];
        }
        // The API accepts at most 62 days back; one day less stays clear of time zone edges.
        $day = max(self::day($first), self::day(strtotime('-61 days')));
        $counts = [];
        foreach ($db->executeQuery('SELECT changed_at FROM ' . self::TABLE . ' WHERE state = ? AND changed_at >= ? AND ' . $this->scope->pageCondition('page_uid'), ['ready', strtotime($day)])
            ->fetchFirstColumn() as $time) {
            $counts[self::day((int)$time)] = ($counts[self::day((int)$time)] ?? 0) + 1;
        }
        $rows = [];
        for ($today = self::day(time()); $day < $today; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $rows[] = ['day' => $day, 'count' => $counts[$day] ?? 0];
        }
        return $rows;
    }

    /** Up to 20 queued variants in the unchanged fiCMS fiCompress format; the worker hashes their bytes here. */
    public function candidates(int $limit, string $host): array
    {
        $db = $this->db();
        $jobs = $db->executeQuery(
            'SELECT * FROM ' . self::TABLE . ' WHERE uid IN (' . $this->currentJobs() . ') AND state = ? AND processed_uid > 0 ORDER BY uid LIMIT ' . max(1, min(20, $limit)), ['queued'],
        )->fetchAllAssociative();
        $images = [];
        foreach ($jobs as $job) {
            try {
                $file = $this->jobFile($job);
                $url = $file->getStorage()->isPublic() ? (string)$file->getPublicUrl() : '';
                $source = $this->source($file);
                $hash = hash('sha256', $source);
                if ($url === '') {
                    throw new RuntimeException('Source unavailable.');
                }
                $db->update(self::TABLE, ['source_hash' => $hash, 'source_size' => strlen($source)], ['uid' => $job['uid'], 'state' => 'queued']);
                $url = str_starts_with($url, '//') ? 'https:' . $url
                    : (parse_url($url, PHP_URL_SCHEME) ? $url : 'https://' . $host . '/' . ltrim($url, '/'));
                $images[] = [
                    'id' => (int)$job['uid'], 'url' => $url,
                    'sha256' => $hash, 'types_hash' => self::TYPES_HASH,
                    'outputs' => ['original' => ['extension' => 'avif', 'width' => (int)$file->getProperty('width')]],
                ];
            } catch (\Exception) {
                // A missing or regenerated variant is found again by the next rendering of its page.
                $db->update(self::TABLE, ['state' => 'failed', 'changed_at' => time()], ['uid' => $job['uid'], 'state' => 'queued']);
            }
        }
        return ['result' => true, 'images' => $images, 'enabled' => true, 'types_hash' => self::TYPES_HASH];
    }

    /** Imports a fiCompress result archive: manifest.json plus images/<id>/original.avif per image. */
    public function import(string $zip): array
    {
        if ($zip === '' || strlen($zip) > 31_391_744 || !class_exists(\ZipArchive::class)) {
            return ['result' => false, 'error' => 'zip_invalid'];
        }
        $path = tempnam(Environment::getVarPath(), 'fitypo-zip-');
        if ($path === false || file_put_contents($path, $zip, LOCK_EX) !== strlen($zip)) {
            return ['result' => false, 'error' => 'zip_store_failed'];
        }
        $archive = new \ZipArchive();
        if ($archive->open($path) !== true) {
            unlink($path);
            return ['result' => false, 'error' => 'zip_open_failed'];
        }
        try {
            $manifest = json_decode((string)$archive->getFromName('manifest.json'), true);
            if (!is_array($manifest['images'] ?? null) || count($manifest['images']) > 20 || $archive->numFiles > 22) {
                return ['result' => false, 'error' => 'manifest_invalid'];
            }
            $result = ['result' => true, 'optimized' => 0, 'skipped' => 0, 'failed' => 0, 'saved_bytes' => 0, 'images' => []];
            $sources = [];
            foreach ($manifest['images'] as $entry) {
                try {
                    $outcome = $this->importImage($archive, is_array($entry) ? $entry : []);
                } catch (\Exception) {
                    $outcome = ['id' => (int)($entry['id'] ?? 0), 'status' => 'failed', 'error' => 'image_unavailable'];
                }
                if (isset($outcome['source_uid'])) {
                    $sources[] = $outcome['source_uid'];
                    unset($outcome['source_uid']);
                }
                $result[$outcome['status']]++;
                $result['saved_bytes'] += $outcome['saved_bytes'] ?? 0;
                $result['images'][] = $outcome;
            }
            $this->flushPages(array_unique($sources));
            return $result;
        } finally {
            $archive->close();
            unlink($path);
        }
    }

    private function importImage(\ZipArchive $archive, array $entry): array
    {
        $uid = (int)($entry['id'] ?? 0);
        if ($uid < 1 || !preg_match('/^[a-f0-9]{64}$/D', (string)($entry['sha256'] ?? ''))) {
            return ['id' => $uid, 'status' => 'failed', 'error' => 'image_manifest_invalid'];
        }
        $bytes = $archive->getFromName('images/' . $uid . '/original.avif');
        $dimensions = is_string($bytes) && strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
        if ($dimensions === false || $dimensions[2] !== IMAGETYPE_AVIF) {
            return ['id' => $uid, 'status' => 'failed', 'error' => 'output_invalid'];
        }
        $db = $this->db();
        return $db->transactional(function () use ($db, $uid, $entry, $bytes, $dimensions): array {
            $job = $db->executeQuery('SELECT * FROM ' . self::TABLE . ' WHERE uid = ? FOR UPDATE', [$uid], [ParameterType::INTEGER])->fetchAssociative();
            if (!$job || !$this->scope->allowsPage((int)$job['page_uid']) || $job['state'] !== 'queued' || !hash_equals($job['source_hash'], $entry['sha256'])
                || ($entry['types_hash'] ?? '') !== self::TYPES_HASH) {
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'source_changed'];
            }
            try {
                $source = $this->jobFile($job);
                $unchanged = hash_equals($job['source_hash'], $this->sourceHash($source));
            } catch (\Exception) {
                $unchanged = false;
            }
            if (!$unchanged) {
                $db->update(self::TABLE, ['state' => 'failed', 'changed_at' => time()], ['uid' => $uid]);
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'source_changed'];
            }
            $width = (int)$source->getProperty('width');
            $height = (int)$source->getProperty('height');
            if ($width > 0 && $height > 0 && ($dimensions[0] !== $width || $dimensions[1] !== $height)) {
                $db->update(self::TABLE, ['state' => 'failed', 'changed_at' => time()], ['uid' => $uid]);
                return ['id' => $uid, 'status' => 'failed', 'error' => 'output_dimensions'];
            }
            if (strlen($bytes) >= (int)$job['source_size']) {
                $db->update(self::TABLE, ['state' => 'no_savings', 'changed_at' => time()], ['uid' => $uid]);
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'no_savings'];
            }
            $file = $this->store($source->getOriginalFile(), $job['source_hash'], $bytes);
            $db->update(self::TABLE, ['state' => 'ready', 'output_uid' => $file->getUid(), 'output_size' => $file->getSize(), 'changed_at' => time()], ['uid' => $uid]);
            return ['id' => $uid, 'status' => 'optimized', 'saved_bytes' => (int)$job['source_size'] - $file->getSize(), 'source_uid' => (int)$job['source_uid']];
        });
    }

    /** The AVIF is a separate FAL file; the original and its references stay unchanged. */
    private function store(File $original, string $hash, string $bytes): File
    {
        $storage = $this->storage->getDefaultStorage() ?? $original->getStorage();
        if (!$storage->isPublic()) {
            $storage = $original->getStorage();
        }
        if (!$storage->isPublic()) {
            throw new RuntimeException('No public output storage.');
        }
        $root = $storage->getRootLevelFolder();
        $root = $storage->hasFolderInFolder('user_upload', $root)
            ? $storage->getFolderInFolder('user_upload', $root)
            : $storage->createFolder('user_upload', $root);
        $folder = $storage->hasFolderInFolder('fitypo-optimized', $root)
            ? $storage->getFolderInFolder('fitypo-optimized', $root)
            : $storage->createFolder('fitypo-optimized', $root);
        $name = 'fitypo-' . $original->getUid() . '-' . substr($hash, 0, 20) . '.avif';
        if ($folder->hasFile($name)) {
            $file = $folder->getFile($name);
            if (!$file instanceof File) {
                throw new RuntimeException('Stored AVIF unavailable.');
            }
            return $file;
        }
        $temporary = tempnam(Environment::getVarPath(), 'fitypo-avif-');
        if ($temporary === false || file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException('Unable to stage AVIF.');
        }
        // TYPO3 13 can process AVIF but its default FAL allow-list omits it. Permit only this
        // validated output for the duration of the import; never change an upload hook's file_types.
        $allowed = $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'];
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] = implode(',', array_unique([...explode(',', $allowed), 'avif']));
        try {
            return $storage->addFile($temporary, $folder, $name, DuplicationBehavior::CANCEL, false);
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] = $allowed;
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** Remove every generated AVIF through FAL, including orphaned or physically missing outputs. */
    public function reset(): int
    {
        $folders = [];
        foreach ($this->storage->findAll() as $storage) {
            if ($storage->hasFolder('user_upload/fitypo-optimized')) {
                $folder = $storage->getFolder('user_upload/fitypo-optimized');
                // Index outputs left by an interrupted import before looking up their file rows.
                $folder->getFiles();
                $folders[] = $folder;
            }
        }
        $outputs = $this->database->getConnectionForTable('sys_file')->executeQuery(
            'SELECT uid, name FROM sys_file WHERE uid IN (SELECT output_uid FROM ' . self::TABLE . ' WHERE output_uid > 0)'
            . " OR identifier LIKE '/user_upload/fitypo-optimized/fitypo-%.avif'",
        )->fetchAllAssociative();
        $removed = 0;
        foreach ($outputs as $output) {
            if (!preg_match('/^fitypo-[0-9]+-[a-f0-9]{20}\.avif$/D', $output['name'])) {
                continue;
            }
            $file = $this->files->getFileObject((int)$output['uid']);
            if (!$file->delete()) {
                throw new RuntimeException('AVIF konnte nicht entfernt werden: Datei ' . $file->getUid());
            }
            // FAL may move a file to a storage's recycler first. Delete it there as well.
            if ($file->getStorage()->hasFile($file->getIdentifier()) && !$file->delete()) {
                throw new RuntimeException('AVIF im Papierkorb konnte nicht entfernt werden: Datei ' . $file->getUid());
            }
            $removed++;
        }
        foreach ($folders as $folder) {
            if ($folder->getFileCount() === 0 && $folder->getSubfolders() === [] && !$folder->delete(false)) {
                throw new RuntimeException('Leerer fiTypo-Ordner konnte nicht entfernt werden.');
            }
        }
        return $removed;
    }

    private static function day(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }

    private function jobFile(array $job): ProcessedFile
    {
        $file = $this->processed->findByUid((int)$job['processed_uid']);
        if ($file->getOriginalFile()->getUid() !== (int)$job['source_uid'] || !self::supportsVariant($file)) {
            throw new RuntimeException('Processed image unavailable or changed.');
        }
        return $file;
    }

    /** Invalidate all known uses once, including pages on which a variant was discovered. */
    private function flushPages(array $sources): void
    {
        if ($sources === []) {
            return;
        }
        $pages = $this->db()->executeQuery(
            'SELECT page_uid FROM ' . self::TABLE . ' WHERE source_uid IN (?)'
            . " UNION SELECT CASE WHEN r.tablenames = 'pages' THEN r.uid_foreign ELSE COALESCE(c.pid, r.pid) END"
            . " FROM sys_file_reference r LEFT JOIN tt_content c ON r.tablenames = 'tt_content' AND c.uid = r.uid_foreign"
            . ' WHERE r.uid_local IN (?) AND r.deleted = 0',
            [$sources, $sources], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        )->fetchFirstColumn();
        $tags = array_map(static fn (int $page): string => 'pageId_' . $page, array_filter(array_map('intval', $pages), fn (int $page): bool => $this->scope->allowsPage($page)));
        try {
            if ($tags !== []) {
                $this->cache->flushCachesInGroupByTags('pages', array_values(array_unique($tags)));
            }
        } catch (\Exception) {
            // The imported files stay; the pages show them once their cache expires.
        }
    }

    /** FAL drivers only guarantee MD5/SHA1; our runner contract uses SHA256 of the bytes. */
    public function sourceHash(ProcessedFile $file): string
    {
        return hash('sha256', $this->source($file));
    }

    private function source(ProcessedFile $file): string
    {
        if (!self::supportsVariant($file) || $file->getSize() > self::MAX_BYTES) {
            throw new RuntimeException('Unsupported image for fiCompress.');
        }
        $contents = $file->getContents();
        if (strlen($contents) > self::MAX_BYTES) {
            throw new RuntimeException('Compression input too large.');
        }
        return $contents;
    }

    private function db(): Connection
    {
        return $this->database->getConnectionForTable(self::TABLE);
    }
}
