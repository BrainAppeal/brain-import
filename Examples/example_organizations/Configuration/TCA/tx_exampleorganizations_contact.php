<?php

declare(strict_types=1);

use BrainAppeal\BrainImport\Examples\Organizations\DataTransformer\ContactDataTransformer;

$importKey = 'organization_import';

return [
    'ctrl' => [
        'title' => 'Contact point',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'hideTable' => true,
    ],
    $importKey => [
        'importGroupKey' => 'organizations',
        'referenceUid' => 'external_id',
        // Contact points have no ID in the source data. The transformer derives one.
        'dataTransformerClass' => ContactDataTransformer::class,
        'deleteMissing' => true,
    ],
    'types' => [
        '0' => ['showitem' => 'title,room,email'],
    ],
    'columns' => [
        'external_id' => [
            'label' => 'External ID',
            'config' => ['type' => 'input', 'readOnly' => true],
            $importKey => ['field' => 'id'],
        ],
        'unit' => [
            'label' => 'Unit',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'tx_exampleorganizations_unit',
                'default' => 0,
            ],
            // Added by the collection, see "childRecordTypes" of the unit table
            $importKey => ['field' => '_parent_tx_exampleorganizations_unit_id'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input', 'max' => 255],
            $importKey => ['field' => 'title'],
        ],
        'room' => [
            'label' => 'Room',
            'config' => ['type' => 'input', 'max' => 32],
            // Optional in the source data: missing values do not produce a warning
            $importKey => ['field' => 'room', 'is_optional' => true],
        ],
        'email' => [
            'label' => 'Email',
            'config' => ['type' => 'email'],
            $importKey => ['field' => 'email', 'is_optional' => true],
        ],
    ],
];
