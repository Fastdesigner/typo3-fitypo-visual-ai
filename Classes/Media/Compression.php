<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use RuntimeException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;

final readonly class Compression
{
    private const TABLE = 'tx_fitypomedia_compress';
    public const MAX_BYTES = 10_000_000;

    public function __construct(private ConnectionPool $database, private ResourceFactory $files, private StorageRepository $storage) {}

    /** Queues each supported original of the page once; a failed run retries after a day. */
    public function ensure(array $page): int
    {
        $files = [];
        foreach ($page['references'] as $reference) {
            if ($reference['canCompress']) {
                $files[$reference['fileId']] = true;
            }
        }
        $jobs = $this->forFiles(array_keys($files));
        $queued = 0;
        foreach (array_keys($files) as $fileId) {
            $job = $jobs[$fileId] ?? null;
            if ($job !== null && ($job['state'] !== 'failed' || $job['changed_at'] > time() - 86400)) {
                continue;
            }
            try {
                $file = $this->files->getFileObject($fileId);
                $source = $this->source($file);
            } catch (\Exception) {
                continue;
            }
            $identity = ['page_uid' => $page['id'], 'source_uid' => $fileId, 'source_hash' => hash('sha256', $source)];
            try {
                $this->db()->insert(self::TABLE, $identity + ['source_size' => strlen($source), 'changed_at' => time()]);
            } catch (UniqueConstraintViolationException) {
                $this->db()->update(self::TABLE, ['state' => 'queued', 'changed_at' => time()], $identity + ['owner_uid' => 0, 'state' => 'failed']);
            }
            $queued++;
        }
        return $queued;
    }

    /** Latest job per original file. */
    public function forFiles(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $jobs = $this->db()->executeQuery(
            'SELECT state, source_uid, source_size, output_size, changed_at FROM ' . self::TABLE
            . ' WHERE uid IN (SELECT MAX(uid) FROM ' . self::TABLE . ' WHERE source_uid IN (?) GROUP BY source_uid)',
            [array_map('intval', $files)], [ArrayParameterType::INTEGER],
        )->fetchAllAssociative();
        return array_column(array_map(static fn (array $job): array => [
            'state' => $job['state'], 'source_uid' => (int)$job['source_uid'], 'source_size' => (int)$job['source_size'],
            'output_size' => (int)$job['output_size'], 'changed_at' => (int)$job['changed_at'],
        ], $jobs), null, 'source_uid');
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
            'SELECT COUNT(*) AS open, MIN(changed_at) AS oldest FROM ' . self::TABLE . ' WHERE state = ?', ['queued'],
        )->fetchAssociative();
        $oldest = (int)($row['oldest'] ?? 0);
        return ['open' => (int)$row['open'], 'oldest' => $oldest > 0 ? min(self::day(time()), self::day($oldest)) : null];
    }

    /** Optimised images per completed day since the first job, at most 61 days back, without gaps. */
    public function done(): array
    {
        $db = $this->db();
        $first = (int)$db->executeQuery('SELECT MIN(changed_at) FROM ' . self::TABLE)->fetchOne();
        if ($first === 0) {
            return [];
        }
        // The API accepts at most 62 days back; one day less stays clear of time zone edges.
        $day = max(self::day($first), self::day(strtotime('-61 days')));
        $counts = [];
        foreach ($db->executeQuery('SELECT changed_at FROM ' . self::TABLE . ' WHERE state = ? AND changed_at >= ?', ['ready', strtotime($day)])
            ->fetchFirstColumn() as $time) {
            $counts[self::day((int)$time)] = ($counts[self::day((int)$time)] ?? 0) + 1;
        }
        $rows = [];
        for ($today = self::day(time()); $day < $today; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $rows[] = ['day' => $day, 'count' => $counts[$day] ?? 0];
        }
        return $rows;
    }

    /** Up to 20 queued originals in the fiCMS fiCompress format, addressed by their public URL on $host. */
    public function candidates(int $limit, string $host): array
    {
        $db = $this->db();
        $jobs = $db->select(['*'], self::TABLE, ['state' => 'queued'], orderBy: ['uid' => 'ASC'], limit: max(1, min(20, $limit)))->fetchAllAssociative();
        $images = [];
        foreach ($jobs as $job) {
            try {
                $file = $this->files->getFileObject((int)$job['source_uid']);
                $url = $file->getStorage()->isPublic() ? (string)$file->getPublicUrl() : '';
                if ($url === '' || !hash_equals($job['source_hash'], hash('sha256', $this->source($file)))) {
                    throw new RuntimeException('Source unavailable or changed.');
                }
                $images[] = [
                    'id' => (int)$job['uid'], 'url' => 'https://' . $host . '/' . ltrim($url, '/'),
                    'sha256' => $job['source_hash'], 'types_hash' => self::TYPES_HASH,
                    'outputs' => ['original' => ['extension' => 'avif', 'width' => (int)$file->getProperty('width')]],
                ];
            } catch (\Exception) {
                // A changed original is queued again with its new hash by the next worker run.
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
            foreach ($manifest['images'] as $entry) {
                $outcome = $this->importImage($archive, is_array($entry) ? $entry : []);
                $result[$outcome['status']]++;
                $result['saved_bytes'] += $outcome['saved_bytes'] ?? 0;
                $result['images'][] = $outcome;
            }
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
        return $db->transactional(function () use ($db, $uid, $entry, $bytes): array {
            $job = $db->executeQuery('SELECT * FROM ' . self::TABLE . ' WHERE uid = ? FOR UPDATE', [$uid], [ParameterType::INTEGER])->fetchAssociative();
            if (!$job || $job['state'] !== 'queued' || !hash_equals($job['source_hash'], $entry['sha256'])
                || ($entry['types_hash'] ?? '') !== self::TYPES_HASH) {
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'source_changed'];
            }
            $original = $this->files->getFileObject((int)$job['source_uid']);
            if (!hash_equals($job['source_hash'], hash('sha256', $this->source($original)))) {
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'source_changed'];
            }
            if (strlen($bytes) >= (int)$job['source_size']) {
                $db->update(self::TABLE, ['state' => 'no_savings', 'changed_at' => time()], ['uid' => $uid]);
                return ['id' => $uid, 'status' => 'skipped', 'error' => 'no_savings'];
            }
            $file = $this->store($original, $job['source_hash'], $bytes);
            $db->update(self::TABLE, ['state' => 'ready', 'output_uid' => $file->getUid(), 'output_size' => $file->getSize(), 'changed_at' => time()], ['uid' => $uid]);
            return ['id' => $uid, 'status' => 'optimized', 'saved_bytes' => (int)$job['source_size'] - $file->getSize()];
        });
    }

    /** The AVIF is a separate FAL file; the original and its references stay unchanged. */
    private function store(File $original, string $hash, string $bytes): File
    {
        $storage = $this->storage->getDefaultStorage() ?? throw new RuntimeException('No default file storage.');
        $root = $storage->getFolder('/user_upload/');
        $folder = $storage->hasFolderInFolder('fitypo-optimized', $root)
            ? $storage->getFolderInFolder('fitypo-optimized', $root)
            : $storage->createFolder('fitypo-optimized', $root);
        $name = 'fitypo-' . $original->getUid() . '-' . substr($hash, 0, 20) . '.avif';
        if ($folder->hasFile($name)) {
            return $folder->getFile($name);
        }
        $temporary = tempnam(Environment::getVarPath(), 'fitypo-avif-');
        if ($temporary === false || file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException('Unable to stage AVIF.');
        }
        try {
            return $storage->addFile($temporary, $folder, $name, DuplicationBehavior::CANCEL, false);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function day(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }

    private function source(File $file): string
    {
        if (!self::supports($file)) {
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
