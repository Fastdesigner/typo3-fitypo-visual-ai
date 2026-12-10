<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Imaging\IconProvider\BitmapIconProvider;

return [
    'module-fitypo' => [
        'provider' => BitmapIconProvider::class,
        'source' => 'EXT:fitypo/Resources/Public/Icons/Extension.png',
    ],
];
