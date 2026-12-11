<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Media;

use Psr\Http\Message\UriInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;

final readonly class PageMedia
{
    public function __construct(
        private ConnectionPool $database,
        private ResourceFactory $files,
        private SiteFinder $sites,
        private Scope $scope,
    ) {}

    public function siteForSetup(int $pageId): ?Site
    {
        if ($pageId > 0) {
            try {
                return $this->sites->getSiteByPageId($pageId);
            } catch (SiteNotFoundException) {
                // A page outside the site tree does not select a site.
            }
        }
        $sites = $this->sites->getAllSites();
        return $sites === [] ? null : reset($sites);
    }

    /**
     * The site's absolute URL. A relative base (`base: /`) is served on whatever host the request
     * came in on, so it takes that request's origin, as TYPO3's own links do.
     */
    public static function siteUrl(Site $site, UriInterface $request): UriInterface
    {
        $base = $site->getBase();
        return $base->getHost() !== '' ? $base
            : $base->withScheme($request->getScheme())->withHost($request->getHost())->withPort($request->getPort());
    }

    /** Redeem for the configured domain, even when the backend runs on a preview base variant. */
    public static function activationHost(Site $site, UriInterface $request): string
    {
        return strtolower((string)(parse_url((string)($site->getConfiguration()['base'] ?? ''), PHP_URL_HOST) ?: $request->getHost()));
    }

    /** Every host of the installation; one activation covers all of its sites. */
    public function activationHosts(UriInterface $request): array
    {
        return array_values(array_unique(array_map(
            static fn (Site $site): string => self::activationHost($site, $request),
            array_values($this->sites->getAllSites()),
        )));
    }

    /** The page tree's explicit selection, never the setup domain's fallback root. */
    public function selectedPage(int $id, UriInterface $request): ?array
    {
        if ($id < 1) {
            return null;
        }
        $page = $this->database->getConnectionForTable('pages')->select(
            ['title'], 'pages', ['uid' => $id, 'deleted' => 0],
        )->fetchAssociative();
        if (!$page) {
            return null;
        }
        $host = '';
        if (count($this->sites->getAllSites()) > 1) {
            try {
                $host = self::activationHost($this->sites->getSiteByPageId($id), $request);
            } catch (SiteNotFoundException) {
                // A page outside all configured sites has no host to display.
            }
        }
        return ['id' => $id, 'title' => $page['title'], 'host' => $host];
    }

    public function splashImages(Site $site, int $pageId): array
    {
        return array_column($this->visibleImageUsages($site, $pageId, 8), 'reference');
    }

    public function firstImagePage(Site $site): int
    {
        $root = $site->getRootPageId();
        return $this->visibleImageUsages($site, $root, 1)[0]['page'] ?? $root;
    }

    /** Public images used on visible pages of the selected site, unique by original. */
    private function visibleImageUsages(Site $site, int $pageId, int $limit): array
    {
        $query = $this->database->getQueryBuilderForTable('sys_file_reference');
        $query->getRestrictions()->removeAll()
            ->add(new DeletedRestriction())->add(new HiddenRestriction())
            ->add(new StartTimeRestriction())->add(new EndTimeRestriction());
        $expression = $query->expr();
        $query->select('r.uid', 'r.uid_local', 'c.pid')
            ->addSelectLiteral('CASE WHEN ' . $query->quoteIdentifier('p.uid') . ' = ' . $pageId . ' THEN 1 ELSE 0 END AS page_priority')
            ->from('sys_file_reference', 'r')
            ->innerJoin('r', 'tt_content', 'c', $expression->eq('r.uid_foreign', $query->quoteIdentifier('c.uid')))
            ->innerJoin('c', 'pages', 'p', $expression->eq('c.pid', $query->quoteIdentifier('p.uid')))
            ->where(
                $expression->eq('r.tablenames', $query->createNamedParameter('tt_content')),
                $expression->in('p.fe_group', $query->createNamedParameter(['', '0'], \Doctrine\DBAL\ArrayParameterType::STRING)),
                $expression->in('c.fe_group', $query->createNamedParameter(['', '0'], \Doctrine\DBAL\ArrayParameterType::STRING)),
            )
            ->orderBy('page_priority', 'DESC')->addOrderBy('r.uid', 'DESC')->setMaxResults(120);
        $rows = $query->executeQuery()->fetchAllAssociative();
        $images = [];
        foreach ($rows as $row) {
            $fileId = (int)$row['uid_local'];
            if (isset($images[$fileId])) {
                continue;
            }
            try {
                if ($this->sites->getSiteByPageId((int)$row['pid'])->getIdentifier() !== $site->getIdentifier()) {
                    continue;
                }
                $file = $this->files->getFileObject($fileId);
                if ($file->isMissing() || !$file->getStorage()->isPublic()
                    || !in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif'], true)) {
                    continue;
                }
                $images[$fileId] = ['reference' => (int)$row['uid'], 'page' => (int)$row['pid']];
                if (count($images) === $limit) {
                    break;
                }
            } catch (SiteNotFoundException | \TYPO3\CMS\Core\Resource\Exception\ResourceDoesNotExistException) {
                continue;
            }
        }
        return array_values($images);
    }

    /** Pages whose visible content elements use images; the worker processes them in this order. */
    public function imagePages(): array
    {
        $query = $this->database->getQueryBuilderForTable('sys_file_reference');
        $query->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());
        return array_map('intval', $query->select('c.pid')->distinct()
            ->from('sys_file_reference', 'r')
            ->innerJoin('r', 'tt_content', 'c', $query->expr()->eq('r.uid_foreign', $query->quoteIdentifier('c.uid')))
            ->where($query->expr()->eq('r.tablenames', $query->createNamedParameter('tt_content')))
            ->andWhere($this->scope->pageCondition('c.pid'))
            ->orderBy('c.pid')->executeQuery()->fetchFirstColumn());
    }

    public function context(int $pageId, UriInterface $request): ?array
    {
        if ($pageId < 1 || !$this->scope->allowsPage($pageId)) {
            return null;
        }
        $pageQuery = $this->database->getQueryBuilderForTable('pages');
        $pageQuery->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $page = $pageQuery->select('uid', 'title', 'sys_language_uid')->from('pages')
            ->where($pageQuery->expr()->eq('uid', $pageQuery->createNamedParameter($pageId, \Doctrine\DBAL\ParameterType::INTEGER)))
            ->executeQuery()->fetchAssociative();
        if (!$page) {
            return null;
        }
        try {
            $site = $this->sites->getSiteByPageId($pageId);
            $language = $site->getLanguageById((int)$page['sys_language_uid'])->getLocale()->getName();
        } catch (\TYPO3\CMS\Core\Exception\SiteNotFoundException | \InvalidArgumentException) {
            return null;
        }
        $query = $this->database->getQueryBuilderForTable('sys_file_reference');
        $query->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());
        $rows = $query->select('r.uid', 'c.header', 'c.bodytext', 'c.sys_language_uid')
            ->from('sys_file_reference', 'r')
            ->innerJoin('r', 'tt_content', 'c', $query->expr()->eq('r.uid_foreign', $query->quoteIdentifier('c.uid')))
            ->where(
                $query->expr()->eq('c.pid', $query->createNamedParameter($pageId, \Doctrine\DBAL\ParameterType::INTEGER)),
                $query->expr()->eq('r.tablenames', $query->createNamedParameter('tt_content')),
            )
            ->orderBy('c.sorting')->addOrderBy('r.sorting_foreign')->addOrderBy('r.uid')
            ->setMaxResults(100)->executeQuery()->fetchAllAssociative();
        $references = [];
        foreach ($rows as $row) {
            try {
                $reference = $this->files->getFileReferenceObject((int)$row['uid']);
                $file = $reference->getOriginalFile();
                if ($file->isMissing() || !str_starts_with($file->getMimeType(), 'image/')) {
                    continue;
                }
                $locale = $site->getLanguageById(max(0, (int)$row['sys_language_uid']))->getLocale()->getName();
                $references[] = [
                    'id' => (int)$row['uid'],
                    'fileId' => $file->getUid(),
                    'filename' => $file->getName(),
                    'header' => trim((string)$row['header']),
                    'text' => mb_substr(trim(html_entity_decode(strip_tags((string)$row['bodytext']), ENT_QUOTES | ENT_HTML5)), 0, 500),
                    'alt' => (string)$reference->getProperty('alternative'),
                    'language' => $locale,
                    'canAnalyse' => Analysis::supports($file),
                    'canCompress' => Compression::supports($file),
                ];
            } catch (\TYPO3\CMS\Core\Exception | \InvalidArgumentException) {
                continue;
            }
        }
        $root = $this->database->getConnectionForTable('pages')->select(
            ['description'], 'pages', ['uid' => $site->getRootPageId(), 'deleted' => 0],
        )->fetchAssociative();
        return [
            'id' => $pageId, 'title' => $page['title'], 'site' => (string)self::siteUrl($site, $request), 'siteIdentifier' => $site->getIdentifier(), 'language' => $language,
            'business' => BusinessContext::forSite($site, $root ?: []), 'references' => $references,
        ];
    }
}
