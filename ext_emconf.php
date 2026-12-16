<?php

$EM_CONF['brain_import'] = [
    'title' => 'Brain Import',
    'description' => 'TCA-driven batch imports for TYPO3',
    'category' => 'be',
    'author_company' => 'Brain Appeal GmbH',
    'state' => 'alpha',
    'version' => '0.1.0',
    'constraints' => [
        'depends' => ['typo3' => '13.4.0-13.4.99', 'php' => '8.2.0-8.5.99'],
    ],
];
