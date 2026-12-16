<?php

declare(strict_types=1);

$key = 'book_import';
return [
    'ctrl' => [
        'title' => 'Book',
        'label' => 'title',
        'crdate' => 'crdate',
        'tstamp' => 'tstamp',
    ],
    $key => [
        'importGroupKey' => 'books',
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
