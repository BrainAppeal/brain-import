<?php

declare(strict_types=1);

use BrainAppeal\BrainImport\Examples\Publications\DataTransformer\PublicationDataTransformer;

$importKey = 'publication_import';

return [
    'ctrl' => [
        'title' => 'Publication',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
    ],
    $importKey => [
        'importGroupKey' => 'publications',
        'referenceUid' => 'external_id',
        // Flattens the nested search result and derives additional fields
        'dataTransformerClass' => PublicationDataTransformer::class,
    ],
    'types' => [
        '0' => ['showitem' => 'title,publisher,publication_year,resource_type,link,cover'],
    ],
    'columns' => [
        'external_id' => [
            'label' => 'Record ID',
            'config' => ['type' => 'input', 'readOnly' => true],
            // An array is a path into the nested source data: $doc['pnx']['control']['recordid'][0]
            $importKey => ['field' => ['pnx', 'control', 'recordid', 0]],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input', 'max' => 255],
            // Values longer than the column are cropped
            $importKey => ['field' => ['pnx', 'display', 'title', 0]],
        ],
        'publisher' => [
            'label' => 'Publisher',
            'config' => ['type' => 'input', 'max' => 255],
            // Missing in some records
            $importKey => ['field' => ['pnx', 'display', 'publisher', 0], 'is_optional' => true],
        ],
        'publication_year' => [
            'label' => 'Year',
            'config' => ['type' => 'number'],
            // Derived by the data transformer from the free text date
            $importKey => ['field' => '_publication_year'],
        ],
        'resource_type' => [
            'label' => 'Type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'Other', 'value' => 0],
                    ['label' => 'Book', 'value' => 1],
                    ['label' => 'Article', 'value' => 2],
                    ['label' => 'Thesis', 'value' => 3],
                ],
            ],
            $importKey => [
                'field' => ['pnx', 'display', 'type', 0],
                'mapValues' => ['book' => 1, 'article' => 2, 'dissertation' => 3],
            ],
        ],
        'link' => [
            'label' => 'Link',
            'config' => ['type' => 'link', 'allowedTypes' => ['url']],
            $importKey => ['field' => '_link', 'is_optional' => true],
        ],
        'cover' => [
            'label' => 'Cover',
            'config' => [
                'type' => 'file',
                'maxitems' => 1,
                'allowed' => 'common-image-types',
            ],
            // Files are processed after the records have been written. "is_local" copies files from the
            // file system instead of downloading them. Requires the option "importTargetResourceIdentifier".
            $importKey => [
                'field' => '_cover',
                'custom_process' => 'files',
                'is_local' => true,
                'alt_text_source_field' => ['pnx', 'display', 'title', 0],
            ],
        ],
        'source_modified' => [
            'label' => 'Modified in the source system',
            'config' => ['type' => 'datetime', 'readOnly' => true],
            // Unix timestamp prepared by the data transformer, see getLastUpdateTargetTcaField()
            $importKey => ['field' => '_modified'],
        ],
    ],
];
