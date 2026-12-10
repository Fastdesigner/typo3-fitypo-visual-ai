<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationPathDoesNotExistException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** One installation-wide access and test-page boundary for rendering, jobs and reporting. */
final readonly class Scope
{
    private string $selection;
    private \stdClass $state;

    public function __construct(ExtensionConfiguration $configuration, private ConnectionPool $database, private ApiClient $api)
    {
        try {
            $this->selection = trim((string)($configuration->get('fitypo', 'testPageIds') ?? ''));
        } catch (ExtensionConfigurationExtensionNotConfiguredException|ExtensionConfigurationPathDoesNotExistException) {
            // Until TYPO3 synchronises the new setting after an update, the whole installation is in scope.
            $this->selection = '';
        }
        $this->state = new \stdClass();
    }

    public function isTestMode(): bool
    {
        return $this->selection !== '';
    }

    /** Exact pages, including every translation of a selected page; never descendants. */
    public function testPages(): array
    {
        $value = $this->selection;
        return $value === '' ? [] : array_values(array_unique(array_filter(array_map('intval', explode(',', $value)), static fn (int $id): bool => $id > 0)));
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
