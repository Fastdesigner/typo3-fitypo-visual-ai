<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use RuntimeException;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Registry;

/** The backend and CLI undo the complete installation, independently of the test-page scope. */
final readonly class Reset
{
    public function __construct(
        private ConnectionPool $database,
        private ApiClient $api,
        private Tagging $tagging,
        private Compression $compression,
        private CacheManager $cache,
        private Registry $registry,
    ) {}

    public function available(): bool
    {
        if ($this->api->hasLocalActivation()) {
            return true;
        }
        foreach (['tx_fitypo_analysis', 'tx_fitypo_compress'] as $table) {
            if ($this->database->getConnectionForTable($table)->select(['uid'], $table, [], [], [], 1)->fetchOne()) {
                return true;
            }
        }
        return $this->registry->get('fitypo', 'reset_pages', []) !== [];
    }

    public function run(): array
    {
        $result = ['restored' => 0, 'skipped' => 0, 'categories_removed' => 0, 'files_removed' => 0, 'pages_flushed' => 0,
            'activation_removed' => false, 'errors' => []];
        try {
            // Stop delivery, callbacks and further work before touching any results.
            $this->api->disconnect();
            $result['activation_removed'] = true;
            $db = $this->database->getConnectionForTable('tx_fitypo_analysis');
            $pages = array_values(array_unique(array_filter(array_map('intval', array_merge(
                $this->registry->get('fitypo', 'reset_pages', []),
                $db->executeQuery('SELECT page_uid FROM tx_fitypo_analysis UNION SELECT page_uid FROM tx_fitypo_compress'
                    . " UNION SELECT CASE WHEN r.tablenames = 'pages' THEN r.uid_foreign ELSE COALESCE(c.pid, r.pid) END"
                    . " FROM sys_file_reference r LEFT JOIN tt_content c ON r.tablenames = 'tt_content' AND c.uid = r.uid_foreign"
                    . ' WHERE r.uid IN (SELECT reference_uid FROM tx_fitypo_analysis) OR r.uid_local IN (SELECT source_uid FROM tx_fitypo_compress)')
                    ->fetchFirstColumn(),
            )))));
            // Keep the cache work across a partial failure, even after files have been removed.
            $this->registry->set('fitypo', 'reset_pages', $pages);
            $jobs = $db->executeQuery('SELECT a.reference_uid, a.result_text, (SELECT o.source_alt FROM tx_fitypo_analysis o'
                // The text before fiTypo's first write; failed or skipped jobs never wrote.
                . " WHERE o.reference_uid = a.reference_uid AND o.state = 'applied' ORDER BY o.uid LIMIT 1) AS original_alt"
                . " FROM tx_fitypo_analysis a WHERE a.state = 'applied' AND a.uid IN"
                . " (SELECT MAX(uid) FROM tx_fitypo_analysis WHERE state = 'applied' GROUP BY reference_uid)")->fetchAllAssociative();
            foreach ($jobs as $job) {
                $id = (int)$job['reference_uid'];
                $reference = $db->select(['alternative', 'deleted'], 'sys_file_reference', ['uid' => $id])->fetchAssociative();
                $state = 'reset_missing';
                if ($reference && !(int)$reference['deleted']) {
                    if ((string)$reference['alternative'] !== (string)$job['result_text']) {
                        $result['skipped']++;
                        $state = 'reset_skipped';
                    } else {
                        $text = (string)$job['original_alt'];
                        if (Records::write(['sys_file_reference' => [$id => ['alternative' => $text]]]) === null
                            || (string)$db->select(['alternative'], 'sys_file_reference', ['uid' => $id])->fetchOne() !== $text) {
                            throw new RuntimeException('Alt-Text konnte nicht wiederhergestellt werden: Referenz ' . $id);
                        }
                        $result['restored']++;
                        $state = 'reset_restored';
                    }
                }
                // Completed references are not counted again when a later phase fails.
                $db->update('tx_fitypo_analysis', ['state' => $state], ['reference_uid' => $id, 'state' => 'applied']);
            }
            $result['categories_removed'] = $this->tagging->reset();
            $result['files_removed'] = $this->compression->reset();
            if ($pages !== []) {
                $this->cache->flushCachesInGroupByTags('pages', array_map(static fn (int $id): string => 'pageId_' . $id, $pages));
                $result['pages_flushed'] = count($pages);
            }
            $db->delete('tx_fitypo_analysis', []);
            $this->database->getConnectionForTable('tx_fitypo_compress')->delete('tx_fitypo_compress', []);
            $this->registry->removeAllByNamespace('fitypo');
        } catch (\Throwable $error) {
            // The journal remains for the next run. The installation stays stopped.
            $result['errors'][] = $error->getMessage();
        }
        return $result;
    }
}
