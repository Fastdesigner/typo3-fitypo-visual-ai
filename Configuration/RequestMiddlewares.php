<?php

declare(strict_types=1);

use Fastdesign\FicmsMedia\Middleware\AnalysisBridge;

return [
    'frontend' => [
        'fastdesign/ficms-media-analysis' => [
            'target' => AnalysisBridge::class,
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
