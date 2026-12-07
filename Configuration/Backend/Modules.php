<?php

declare(strict_types=1);

use Fastdesign\FitypoMedia\Controller\MediaController;

return [
    'web_fitypo_media' => [
        'parent' => 'content',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'access' => 'admin',
        'path' => '/module/web/fitypo-media',
        'iconIdentifier' => 'module-file',
        'labels' => 'LLL:EXT:fitypo_media/Resources/Private/Language/Module.xlf',
        'routes' => [
            '_default' => ['target' => MediaController::class . '::handle'],
        ],
    ],
];
