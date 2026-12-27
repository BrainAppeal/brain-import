<?php

declare(strict_types=1);

// Contains no import configuration, see BookMappingProvider
return [
    'ctrl' => [
        'title' => 'Book',
        'label' => 'title',
        'crdate' => 'crdate',
        'tstamp' => 'tstamp',
    ],
    'types' => ['0' => ['showitem' => 'external_id,title']],
    'columns' => [
        'external_id' => ['label' => 'External ID', 'config' => ['type' => 'number']],
        'title' => ['label' => 'Title', 'config' => ['type' => 'input']],
    ],
];
