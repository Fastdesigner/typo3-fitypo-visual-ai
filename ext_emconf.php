<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'fiTypo',
    'description' => 'Image optimisation (fiTypo Media) and AI alt texts (fiTypo Visual AI) for TYPO3',
    'category' => 'module',
    'author' => 'Fastdesign',
    'author_company' => 'Fastdesign',
    'state' => 'stable',
    'version' => '0.2.0',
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
