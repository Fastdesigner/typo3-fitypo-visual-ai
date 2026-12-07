<?php

declare(strict_types=1);

use Fastdesign\FicmsMedia\Middleware\AnalysisBridge;
use Fastdesign\FicmsMedia\Middleware\RunnerBridge;

return [
    'frontend' => [
        'fastdesign/ficms-media-analysis' => [
            'target' => AnalysisBridge::class,
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        'fastdesign/ficms-media-runner' => [
            'target' => RunnerBridge::class,
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
