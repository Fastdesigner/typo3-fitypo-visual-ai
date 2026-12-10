<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Information\Typo3Version;
use Fastdesign\FitypoMedia\Controller\MediaController;

return [
    'web_fitypo' => [
        'parent' => (new Typo3Version())->getMajorVersion() >= 14 ? 'content' : 'web',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'access' => 'admin',
        'path' => '/module/web/fitypo',
        'iconIdentifier' => 'module-fitypo',
        'labels' => 'LLL:EXT:fitypo/Resources/Private/Language/Module.xlf',
        'routes' => [
            '_default' => ['target' => MediaController::class . '::handle'],
        ],
    ],
];
