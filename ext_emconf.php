<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'fiTypo Visual AI',
    'description' => 'Faster pages and better alt texts for the images on your TYPO3 site, handled automatically in the background. fiTypo Media turns the images your pages show into much smaller AVIF files and delivers them to your visitors; originals and their references stay untouched. fiTypo Visual AI includes Media and adds AI alt texts and image categories: each alt text fits the page and the spot where the image is used, for screen readers and search engines. If an editor changes a text, the editor\'s version stays. The backend module Content > fiTypo Visual AI shows which images are done, file sizes before and after, and the savings over time. No cron job or server setup needed. Install for free; one activation covers the whole TYPO3 installation including all its sites, after ordering at fastdesign.de (fiTypo Media 5 EUR, fiTypo Visual AI 30 EUR per domain and month, plus VAT). The activation code arrives by email. Images are processed by the Fastdesign service.',
    'category' => 'module',
    'author' => 'Fastdesign',
    'author_company' => 'Fastdesign',
    'state' => 'stable',
    'version' => '0.4.4',
    'constraints' => [
        'depends' => [
            'php' => '8.2.0-8.5.99',
            'typo3' => '13.4.0-14.99.99',
            'backend' => '13.4.0-14.99.99',
            'fluid' => '13.4.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'dashboard' => '13.4.0-14.99.99',
        ],
    ],
];
