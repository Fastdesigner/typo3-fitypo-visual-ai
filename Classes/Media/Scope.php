<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** One installation-wide access and test-page boundary for rendering, jobs and reporting. */
final readonly class Scope
{
    // Configuration survives deployments and Reset's operational fitypo namespace.
    private const NAMESPACE = 'fitypo_scope';
    private const KEY = 'test_pages';
    private \stdClass $state;

    public function __construct(private Registry $registry, private ConnectionPool $database, private ApiClient $api, private CacheManager $cache)
    {
        $this->state = (object)['selection' => $registry->get(self::NAMESPACE, self::KEY, [])];
    }

    public function isTestMode(): bool
    {
        return $this->state->selection !== [];
    }

    /** Exact pages, including every translation of a selected page; never descendants. */
    public function testPages(): array
    {
        $value = $this->state->selection;
        // A malformed nonempty registry value must never widen the scope.
        return is_array($value) ? array_values(array_unique(array_filter($value, static fn ($id): bool => is_int($id) && $id > 0))) : [];
    }

    /** Titles for the module; retain missing IDs so deletion cannot silently end test mode. */
    public function testPageDetails(): array
    {
        if (isset($this->state->details)) {
            return $this->state->details;
        }
        $ids = $this->testPages();
        $rows = $ids === [] ? [] : $this->database->getConnectionForTable('pages')->executeQuery(
            'SELECT uid, title, l10n_parent FROM pages WHERE deleted = 0 AND uid IN (' . implode(',', $ids) . ')',
        )->fetchAllAssociativeIndexed();
        return $this->state->details = array_map(static fn (int $id): array => [
            'id' => $id, 'title' => $rows[$id]['title'] ?? ('Seite ' . $id),
            'original' => (int)($rows[$id]['l10n_parent'] ?? 0) ?: $id,
        ], $ids);
    }

    /** Independent of activation, so the boundary can be set before the first work step. */
    public function isTestPage(int $id): bool
    {
        $page = $this->page($id);
        $original = (int)($page['l10n_parent'] ?? 0) ?: $id;
        return $id > 0 && in_array($original, array_column($this->testPageDetails(), 'original'), true);
    }

    public function addTestPage(int $id): void
    {
        $page = $this->page($id);
        if (!$page || $this->isTestPage($id)) {
            return;
        }
        $original = (int)$page['l10n_parent'] ?: $id;
        $this->save([...$this->testPages(), $original], [$original]);
    }

    /** False requests confirmation instead of removing the last selected page. */
    public function removeTestPage(int $id): bool
    {
        if (!$this->isTestPage($id)) {
            return true;
        }
        $page = $this->page($id);
        $original = (int)($page['l10n_parent'] ?? 0) ?: $id;
        $remaining = array_column(array_filter($this->testPageDetails(), static fn (array $selected): bool => $selected['original'] !== $original), 'id');
        if ($remaining === []) {
            return false;
        }
        $this->save($remaining, [$original]);
        return true;
    }

    public function endTestMode(): void
    {
        // Pages outside the boundary never linked an AVIF; work extends to them through the regular discovery.
        $this->save([], []);
    }

    /** $changed: pages entering or leaving the boundary, whose cached HTML must follow it. */
    private function save(array $pages, array $changed): void
    {
        $narrowed = !$this->isTestMode() && $pages !== [] && $this->api->hasActiveAccess();
        $this->registry->set(self::NAMESPACE, self::KEY, $pages);
        $this->state->selection = $pages;
        unset($this->state->pages, $this->state->details);
        if ($narrowed) {
            // Every cached page of the whole installation may still link AVIF files.
            $this->cache->flushCachesInGroup('pages');
        } elseif ($changed !== []) {
            $this->cache->flushCachesInGroupByTags('pages', array_map(static fn (int $id): string => 'pageId_' . $id, $changed));
        }
    }

    private function page(int $id): array|false
    {
        return $this->database->getConnectionForTable('pages')->select(
            ['title', 'l10n_parent'], 'pages', ['uid' => $id, 'deleted' => 0],
        )->fetchAssociative();
    }

    /** $column is an internal SQL identifier, never user input. An invalid nonempty list fails closed. */
    public function pageCondition(string $column): string
    {
        if (!$this->api->hasActiveAccess()) {
            return '1=0';
        }
        if (!$this->isTestMode()) {
            return '1=1';
        }
        $ids = implode(',', $this->testPages()) ?: '0';
        $base = 'SELECT CASE WHEN l10n_parent > 0 THEN l10n_parent ELSE uid END FROM pages WHERE uid IN (' . $ids . ')';
        return $column . ' IN (SELECT uid FROM pages WHERE deleted = 0 AND (uid IN (' . $base . ') OR l10n_parent IN (' . $base . ')))';
    }

    public function allowsPage(int $page): bool
    {
        if (!$this->api->hasActiveAccess() || $page < 1) {
            return false;
        }
        if (!$this->isTestMode()) {
            return true;
        }
        $this->state->pages ??= [];
        return $this->state->pages[$page] ??= (bool)$this->database->getConnectionForTable('pages')->executeQuery(
            'SELECT uid FROM pages WHERE uid = ? AND deleted = 0 AND ' . $this->pageCondition('uid'), [$page],
        )->fetchOne();
    }

    /** Check the reference's current content page too, in case an editor moved it after queuing. */
    public function referenceCondition(string $column): string
    {
        return $column . " IN (SELECT sr.uid FROM sys_file_reference sr JOIN tt_content sc ON sc.uid = sr.uid_foreign"
            . " WHERE sr.tablenames = 'tt_content' AND sr.deleted = 0 AND sc.deleted = 0 AND " . $this->pageCondition('sc.pid') . ')';
    }
}
