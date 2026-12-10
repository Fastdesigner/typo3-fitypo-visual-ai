<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * TYPO3 categories of image files. fiTypo keeps its own categories below one parent category;
 * categories an editor assigns elsewhere stay on the file untouched.
 */
final readonly class Tagging
{
    private const PARENT = 'fiTypo Bildthemen';

    public function __construct(private ConnectionPool $database, private ResourceFactory $files) {}

    /** Category titles of each file's default-language metadata, keyed by file uid. */
    public function forFiles(array $files): array
    {
        if ($files === []) {
            return [];
        }
        $rows = $this->database->getConnectionForTable('sys_category')->executeQuery(
            'SELECT m.file, c.title FROM sys_category_record_mm mm JOIN sys_category c ON c.uid = mm.uid_local AND c.deleted = 0'
            . ' JOIN sys_file_metadata m ON m.uid = mm.uid_foreign'
            . " WHERE mm.tablenames = 'sys_file_metadata' AND mm.fieldname = 'categories' AND m.sys_language_uid = 0 AND m.file IN (?)"
            . ' ORDER BY mm.sorting_foreign, c.title',
            [array_map('intval', $files)], [ArrayParameterType::INTEGER],
        )->fetchAllAssociative();
        $titles = [];
        foreach ($rows as $row) {
            $titles[(int)$row['file']][] = $row['title'];
        }
        return $titles;
    }

    /** Replaces fiTypo's categories of one file with the given titles. */
    public function assign(int $file, array $titles): void
    {
        $metadata = (int)($this->files->getFileObject($file)->getMetaData()->get()['uid'] ?? 0);
        $parent = $this->parent();
        if ($metadata === 0 || $parent === 0) {
            return;
        }
        $db = $this->database->getConnectionForTable('sys_category');
        $existing = [];
        foreach ($db->select(['uid', 'title'], 'sys_category', ['parent' => $parent, 'deleted' => 0])->fetchAllAssociative() as $row) {
            $existing[mb_strtolower($row['title'])] = (int)$row['uid'];
        }
        $wanted = $missing = [];
        foreach ($titles as $title) {
            $key = mb_strtolower($title);
            if (isset($existing[$key])) {
                $wanted[] = $existing[$key];
            } else {
                $missing['NEW' . count($missing)] = ['pid' => 0, 'parent' => $parent, 'title' => $title];
            }
        }
        if ($missing !== []) {
            $wanted = [...$wanted, ...array_values($this->write(['sys_category' => $missing]))];
        }
        $current = $db->executeQuery(
            'SELECT c.uid, c.parent FROM sys_category_record_mm mm JOIN sys_category c ON c.uid = mm.uid_local'
            . " WHERE mm.tablenames = 'sys_file_metadata' AND mm.fieldname = 'categories' AND mm.uid_foreign = ? ORDER BY mm.sorting_foreign",
            [$metadata],
        )->fetchAllAssociative();
        $editors = array_map('intval', array_column(array_filter($current, static fn (array $row): bool => (int)$row['parent'] !== $parent), 'uid'));
        $next = array_values(array_unique([...$editors, ...$wanted]));
        if ($next !== array_map('intval', array_column($current, 'uid'))) {
            $this->write(['sys_file_metadata' => [$metadata => ['categories' => implode(',', $next)]]]);
        }
    }

    /** Remove our category tree and its relations, preserving every category outside it. */
    public function reset(): int
    {
        $db = $this->database->getConnectionForTable('sys_category');
        $ids = array_map('intval', $db->select(['uid'], 'sys_category', ['title' => self::PARENT, 'parent' => 0, 'pid' => 0])->fetchFirstColumn());
        $level = $ids;
        while ($level !== []) {
            $level = array_values(array_diff(array_map('intval', $db->executeQuery(
                'SELECT uid FROM sys_category WHERE parent IN (?)', [$level], [ArrayParameterType::INTEGER],
            )->fetchFirstColumn()), $ids));
            $ids = [...$ids, ...$level];
        }
        if ($ids === []) {
            return 0;
        }
        // Metadata counters and TYPO3's reference index are maintained by DataHandler.
        $relations = $db->executeQuery("SELECT DISTINCT uid_foreign FROM sys_category_record_mm WHERE tablenames = 'sys_file_metadata'"
            . " AND fieldname = 'categories' AND uid_local IN (?)", [$ids], [ArrayParameterType::INTEGER])->fetchFirstColumn();
        foreach ($relations as $metadata) {
            $keep = $db->executeQuery("SELECT uid_local FROM sys_category_record_mm WHERE tablenames = 'sys_file_metadata'"
                . " AND fieldname = 'categories' AND uid_foreign = ? AND uid_local NOT IN (?) ORDER BY sorting_foreign",
                [(int)$metadata, $ids], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER])->fetchFirstColumn();
            if (Records::write(['sys_file_metadata' => [(int)$metadata => ['categories' => implode(',', $keep)]]]) === null) {
                throw new \RuntimeException('fiTypo-Kategorien konnten nicht entfernt werden.');
            }
        }
        if (Records::delete('sys_category', array_reverse($ids)) === false) {
            throw new \RuntimeException('fiTypo-Kategorien konnten nicht gelöscht werden.');
        }
        $db->executeStatement('DELETE FROM sys_category_record_mm WHERE uid_local IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        return $db->executeStatement('DELETE FROM sys_category WHERE uid IN (?)', [$ids], [ArrayParameterType::INTEGER]);
    }

    private function parent(): int
    {
        $uid = (int)$this->database->getConnectionForTable('sys_category')
            ->select(['uid'], 'sys_category', ['title' => self::PARENT, 'parent' => 0, 'pid' => 0, 'deleted' => 0])->fetchOne();
        return $uid ?: (int)($this->write(['sys_category' => ['NEW0' => ['pid' => 0, 'title' => self::PARENT]]])['NEW0'] ?? 0);
    }

    /** @return array<string, int> uids of created records by their NEW placeholder */
    private function write(array $data): array
    {
        $created = Records::write($data);
        if ($created === null) {
            error_log('fiTypo could not write image categories.');
        }
        return $created ?? [];
    }
}
