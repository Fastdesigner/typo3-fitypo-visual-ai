<?php

declare(strict_types=1);

namespace Fastdesign\FitypoMedia\Controller;

use Fastdesign\FitypoMedia\Media\ApiClient;
use Fastdesign\FitypoMedia\Media\Analysis;
use Fastdesign\FitypoMedia\Media\Compression;
use Fastdesign\FitypoMedia\Media\ImageProgress;
use Fastdesign\FitypoMedia\Media\PageMedia;
use Fastdesign\FitypoMedia\Media\Statistics;
use Fastdesign\FitypoMedia\Media\Tagging;
use Fastdesign\FitypoMedia\Media\Reset;
use Fastdesign\FitypoMedia\Media\Scope;
use Fastdesign\FitypoMedia\Media\Work;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Page\PageRenderer;

final readonly class MediaController
{
    private const ROUTE = 'web_fitypo';

    public function __construct(
        private ModuleTemplateFactory $templates,
        private FormProtectionFactory $protection,
        private UriBuilder $uri,
        private PageMedia $media,
        private Analysis $analysis,
        private Compression $compression,
        private ApiClient $api,
        private AssetCollector $assets,
        private PageRenderer $pageRenderer,
        private Statistics $statistics,
        private Tagging $tagging,
        private Work $work,
        private Scope $scope,
        private Reset $reset,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $GLOBALS['BE_USER'];
        if (!$user->isAdmin() || (int)$user->workspace !== 0) {
            return new JsonResponse(['error' => 'denied'], 403);
        }
        $query = $request->getQueryParams();
        $pageId = filter_var($query['id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $access = $this->api->access();
        $this->api->rememberAccess($access);
        $status = $access['status'];
        $needsActivation = in_array($status, ['unconfigured', 'inactive', 'unauthorized'], true);
        $setup = $needsActivation || ($status !== 'active' && isset($query['setup']));
        if ($pageId === 0) {
            $site = $this->media->siteForSetup(0);
            $pageId = $site ? ($setup ? $site->getRootPageId() : $this->media->firstImagePage($site)) : 0;
        }
        $site = $this->media->siteForSetup($pageId);
        $domain = $site ? PageMedia::activationHost($site, $request->getUri()) : '';
        $context = $setup ? null : $this->media->context($pageId, $request->getUri());
        $url = $this->uri->buildUriFromRoute(self::ROUTE, ['id' => $pageId]);
        $setupUrl = $this->uri->buildUriFromRoute(self::ROUTE, ['id' => $pageId, 'setup' => 1]);
        $protection = $this->protection->createFromRequest($request);
        $setupFailed = false;
        $scopeConfirmation = false;
        $resetConfirmation = false;
        $resetResult = null;

        if ($request->getMethod() === 'POST') {
            $body = (array)$request->getParsedBody();
            $action = $body['action'] ?? '';
            if (!is_string($body['formToken'] ?? null)
                || !$protection->validateToken($body['formToken'], self::ROUTE, 'write', (string)$pageId)) {
                return new JsonResponse(['error' => 'invalid_form'], 403);
            }
            $returnUrl = $setup ? $setupUrl : $url;
            if ($action === 'test-page-add') {
                $this->scope->addTestPage($pageId);
                return new RedirectResponse($returnUrl, 303);
            } elseif ($action === 'test-page-remove') {
                if ($this->scope->removeTestPage($pageId)) {
                    return new RedirectResponse($returnUrl, 303);
                }
                $scopeConfirmation = true;
            } elseif ($action === 'test-end-confirm') {
                $scopeConfirmation = $this->scope->isTestMode();
            } elseif ($action === 'test-end') {
                $this->scope->endTestMode();
                return new RedirectResponse($returnUrl, 303);
            } elseif ($action === 'reset-confirm') {
                $resetConfirmation = true;
            } elseif ($action === 'reset') {
                $resetResult = $this->reset->run();
                $setup = true;
                $status = 'unconfigured';
                $context = null;
            } elseif ($action === 'connect' && $setup) {
                $code = $body['activationCode'] ?? null;
                $connected = is_string($code) && preg_match('/^[0-9]{6}$/D', $code)
                    && $this->api->activate($domain, $code);
                if ($connected) {
                    // The first step queues the images and reports them, so fiCompress takes over at once.
                    $this->work->step($request->getUri());
                    return new RedirectResponse($url, 303);
                }
                $setupFailed = true;
            } else {
                return new JsonResponse(['error' => 'invalid_action'], 422);
            }
        }

        $this->assets->addStyleSheet('fitypo-media-brand', 'EXT:fitypo/Resources/Public/Css/onboarding.css');
        $siteRoots = [];
        if (!$setup) {
            $this->assets->addStyleSheet('fitypo-media-workspace', 'EXT:fitypo/Resources/Public/Css/media.css');
            $this->pageRenderer->loadJavaScriptModule('@fastdesign/fitypo/media.js');
        }
        foreach ($this->media->siteRoots($request->getUri()) as $root) {
            $siteRoots[] = $root + ['selected' => $root['id'] === $pageId,
                'url' => (string)$this->uri->buildUriFromRoute(self::ROUTE, ['id' => $root['id']])];
        }
        $busy = false;
        $categories = [];
        if ($context) {
            $analyses = $this->analysis->forReferences(array_column($context['references'], 'id'));
            $files = array_unique(array_column($context['references'], 'fileId'));
            $compressions = $this->compression->forFiles($files);
            $tags = $this->tagging->forFiles($files);
            foreach ($context['references'] as &$reference) {
                $reference += ImageProgress::forReference(
                    $reference, $access['vision'] ? ($analyses[$reference['id']] ?? null) : null, $compressions[$reference['fileId']] ?? null, $access['vision'],
                ) + ['tags' => $tags[$reference['fileId']] ?? []];
                $busy = $busy || $reference['busy'];
            }
            unset($reference);
            $categories = ImageProgress::categories($context['references']);
        }
        $testPages = array_map(fn (array $page): array => $page + [
            'url' => (string)$this->uri->buildUriFromRoute(self::ROUTE, ['id' => $page['id']] + ($setup ? ['setup' => 1] : [])),
        ], $this->scope->testPageDetails());
        $module = $this->templates->create($request);
        $module->setTitle($access['vision'] ? 'fiTypo Visual AI' : 'fiTypo Media');
        $module->assignMultiple([
            'page' => $context,
            'setup' => $setup,
            'setupUrl' => (string)$setupUrl,
            'setupFailed' => $setupFailed,
            'domain' => $domain,
            'testPages' => $testPages,
            'selectedPageId' => $pageId,
            'selectedTestPage' => $this->scope->isTestPage($pageId),
            'scopeConfirmation' => $scopeConfirmation,
            'returnUrl' => (string)($setup ? $setupUrl : $url),
            'testMode' => $this->scope->isTestMode(),
            'resetConfirmation' => $resetConfirmation,
            'resetResult' => $resetResult,
            'status' => $status,
            'vision' => $access['vision'],
            'splashImages' => $setup && $site ? $this->media->splashImages($site, $pageId) : [],
            'siteRoots' => $siteRoots,
            'busy' => $busy,
            'categories' => $categories,
            'stats' => $setup ? null : $this->statistics->site(),
            // The company profile is a TYPO3 site setting and is edited in TYPO3's own settings editor.
            'profileUrl' => $context ? (string)$this->uri->buildUriFromRoute((new Typo3Version())->getMajorVersion() >= 14 ? 'site_configuration.editSettings' : 'site_settings.edit', [
                'site' => $context['siteIdentifier'], 'returnUrl' => (string)$url,
            ]) : '',
            'url' => (string)$url,
            'formToken' => $protection->generateToken(self::ROUTE, 'write', (string)$pageId),
        ]);
        return $module->renderResponse('Media');
    }
}
