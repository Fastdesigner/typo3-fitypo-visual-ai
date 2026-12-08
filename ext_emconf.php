<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'fiTypo',
    'description' => 'Better alt texts and smaller image files for the images already on your TYPO3 site, handled automatically in the background. fiTypo Visual AI writes AI alt texts and adds image categories: each alt text fits the page and the spot where the image is used, for screen readers and search engines. If an editor changes a text, the editor\'s version stays. fiTypo Media compresses every image to a smaller AVIF file and shows the saving; originals and their references stay untouched. Visual AI includes Media. The backend module Content > fiTypo shows which images are described, file sizes before and after, and the progress over time. No cron job or server setup needed. Install for free; activation per TYPO3 domain after ordering at fastdesign.de (fiTypo Media 5 EUR, fiTypo Visual AI 30 EUR per domain and month, plus VAT). The activation code arrives by email. Images are processed by the Fastdesign service.',
    'category' => 'module',
    'author' => 'Fastdesign',
    'author_company' => 'Fastdesign',
    'state' => 'stable',
    'version' => '0.2.1',
    'constraints' => [
        'depends' => [
            'php' => '8.2.0-8.5.99',
            'typo3' => '14.3.0-14.99.99',
            'backend' => '14.3.0-14.99.99',
            'fluid' => '14.3.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'dashboard' => '14.3.0-14.99.99',
        ],
    ],
];
