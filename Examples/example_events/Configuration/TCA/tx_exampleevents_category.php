<?php

declare(strict_types=1);

$importKey = 'event_import';

return [
    'ctrl' => [
        'title' => 'Event category',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
    ],
    $importKey => [
        'importGroupKey' => 'events',
        'referenceUid' => 'external_id',
        // List endpoint /api/categories and detail endpoint /api/categories/{id}
        'apiEndpoint' => 'categories',
        // The category list already contains every mapped field.
        'apiListItemContainsAllData' => true,
    ],
    'types' => [
        '0' => ['showitem' => 'title'],
    ],
    'columns' => [
        'external_id' => [
            'label' => 'External ID',
            'config' => ['type' => 'number', 'readOnly' => true],
            $importKey => ['field' => 'id'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input', 'max' => 255],
            $importKey => ['field' => 'title'],
        ],
    ],
];
