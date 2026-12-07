<?php

declare(strict_types=1);

use Fastdesign\FicmsMedia\Controller\MediaController;

return [
    'web_ficms_media' => [
        'parent' => 'content',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'access' => 'admin',
        'path' => '/module/web/ficms-media',
        'iconIdentifier' => 'module-file',
        'labels' => 'LLL:EXT:ficms_media/Resources/Private/Language/Module.xlf',
        'routes' => [
            '_default' => ['target' => MediaController::class . '::handle'],
        ],
    ],
];
