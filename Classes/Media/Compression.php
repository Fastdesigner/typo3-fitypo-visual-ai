<?php

declare(strict_types=1);

namespace Fastdesign\FicmsMedia\Media;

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
    private const TABLE = 'tx_ficmsmedia_compress';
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

    public function lastSeen(): ?int
    {
        $seen = @filemtime(Environment::getVarPath() . '/ficms-media-runner');
        return $seen === false ? null : $seen;
    }

    public function claim(): array
    {
        if (!touch(Environment::getVarPath() . '/ficms-media-runner')) {
            throw new RuntimeException('Runner heartbeat could not be stored.');
        }
        $db = $this->db();
        $db->executeStatement(
            'UPDATE ' . self::TABLE . ' SET state = ? WHERE state = ? AND changed_at < ?',
            ['queued', 'running', time() - 600],
        );
        $claimedAt = time();
        $job = $db->select(['*'], self::TABLE, ['state' => 'queued'], orderBy: ['uid' => 'ASC'], limit: 1)->fetchAssociative();
        if (!$job || $db->update(self::TABLE, ['state' => 'running', 'changed_at' => $claimedAt], ['uid' => $job['uid'], 'state' => 'queued']) !== 1) {
            return [];
        }
        try {
            $file = $this->files->getFileObject((int)$job['source_uid']);
            $bytes = $this->source($file);
            if (!hash_equals($job['source_hash'], hash('sha256', $bytes))) {
                throw new RuntimeException('Source changed.');
            }
            return ['job' => (int)$job['uid'], 'extension' => $file->getExtension(), 'sha256' => $job['source_hash'],
                'claim' => $claimedAt, 'bytes' => base64_encode($bytes)];
        } catch (\Exception) {
            $this->fail((int)$job['uid']);
            return [];
        }
    }

    public function finish(int $uid, int $claim, string $bytes): void
    {
        $dimensions = strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;
        if ($dimensions === false || $dimensions[2] !== IMAGETYPE_AVIF) {
            throw new RuntimeException('Runner output is not an AVIF.');
        }
        $db = $this->db();
        $db->transactional(function () use ($db, $uid, $claim, $bytes): void {
            $job = $db->executeQuery('SELECT * FROM ' . self::TABLE . ' WHERE uid = ? FOR UPDATE', [$uid], [ParameterType::INTEGER])->fetchAssociative();
            if (!$job || $job['state'] !== 'running' || (int)$job['changed_at'] !== $claim) {
                throw new RuntimeException('The runner claim has expired.');
            }
            $original = $this->files->getFileObject((int)$job['source_uid']);
            if (!hash_equals($job['source_hash'], hash('sha256', $this->source($original)))) {
                throw new RuntimeException('The original image has changed.');
            }
            if (strlen($bytes) >= (int)$job['source_size']) {
                $db->update(self::TABLE, ['state' => 'no_savings', 'changed_at' => time()], ['uid' => $uid]);
                return;
            }
            $storage = $this->storage->getDefaultStorage() ?? throw new RuntimeException('No default file storage.');
            $root = $storage->getFolder('/user_upload/');
            $folder = $storage->hasFolderInFolder('ficms-optimized', $root)
                ? $storage->getFolderInFolder('ficms-optimized', $root)
                : $storage->createFolder('ficms-optimized', $root);
            $name = 'ficms-' . $original->getUid() . '-' . substr($job['source_hash'], 0, 20) . '.avif';
            $temporary = tempnam(Environment::getVarPath(), 'ficms-avif-');
            if ($temporary === false) {
                throw new RuntimeException('Unable to stage AVIF.');
            }
            try {
                if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
                    throw new RuntimeException('Unable to write AVIF.');
                }
                $file = $folder->hasFile($name) ? $folder->getFile($name)
                    : $storage->addFile($temporary, $folder, $name, DuplicationBehavior::CANCEL, false);
            } finally {
                unlink($temporary);
            }
            $db->update(self::TABLE, ['state' => 'ready', 'output_uid' => $file->getUid(), 'output_size' => $file->getSize(), 'changed_at' => time()], ['uid' => $uid]);
        });
    }

    public function fail(int $uid, ?int $claim = null): void
    {
        $target = ['uid' => $uid, 'state' => 'running'];
        if ($claim !== null) {
            $target['changed_at'] = $claim;
        }
        $this->db()->update(self::TABLE, ['state' => 'failed', 'changed_at' => time()], $target);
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
