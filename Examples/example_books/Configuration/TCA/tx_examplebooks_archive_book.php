<?php

declare(strict_types=1);

$key = 'archive_import';
return [
    'ctrl' => [
        'title' => 'Archived book',
        'label' => 'title',
        'crdate' => 'crdate',
        'tstamp' => 'tstamp',
    ],
    $key => [
        'importGroupKey' => 'archive',
        'referenceUid' => 'external_id',
        'targetImportSourceField' => 'catalog',
        'deleteMissing' => true,
    ],
    'types' => ['0' => ['showitem' => 'external_id,title']],
    'columns' => [
        'external_id' => [
            'label' => 'External ID',
            'config' => ['type' => 'number'],
            $key => ['field' => 'id'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input'],
            $key => ['field' => 'name'],
        ],
    ],
];
