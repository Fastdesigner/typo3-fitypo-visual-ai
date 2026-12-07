<?php

declare(strict_types=1);

use Fastdesign\FitypoMedia\Middleware\AnalysisBridge;
use Fastdesign\FitypoMedia\Middleware\RunnerBridge;

return [
    'frontend' => [
        'fastdesign/fitypo-media-analysis' => [
            'target' => AnalysisBridge::class,
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        'fastdesign/fitypo-media-runner' => [
            'target' => RunnerBridge::class,
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
