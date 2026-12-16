<?php

declare(strict_types=1);

$importKey = 'organization_import';

return [
    'ctrl' => [
        'title' => 'Organization unit',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
    ],
    $importKey => [
        'importGroupKey' => 'organizations',
        // String identifiers such as "U-10" are supported. The column type decides how they are compared.
        'referenceUid' => 'external_id',
        // The contact points are nested in the unit data. Each contact point becomes a row of the contact table.
        // The collection removes the list from the unit data and adds the field
        // "_parent_tx_exampleorganizations_unit_id" with the ID of the unit to every contact point.
        'childRecordTypes' => [
            'tx_exampleorganizations_contact' => [
                'identifier' => 'contacts',
                'isListType' => true,
            ],
        ],
        // Units missing in a complete export are removed
        'deleteMissing' => true,
    ],
    'types' => [
        '0' => ['showitem' => 'title,slug,unit_type,parent,contacts'],
    ],
    'columns' => [
        'external_id' => [
            'label' => 'External ID',
            'config' => ['type' => 'input', 'readOnly' => true],
            $importKey => ['field' => 'id'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input', 'max' => 255],
            $importKey => ['field' => 'name'],
        ],
        'slug' => [
            'label' => 'URL segment',
            // Slug fields are filled after each run for new and changed records (PostProcessRecordSlugsEventListener)
            'config' => [
                'type' => 'slug',
                'generatorOptions' => ['fields' => ['title'], 'replacements' => ['/' => '-']],
                'fallbackCharacter' => '-',
                'eval' => 'unique',
            ],
        ],
        'unit_type' => [
            'label' => 'Type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'Other', 'value' => 0],
                    ['label' => 'University', 'value' => 1],
                    ['label' => 'Faculty', 'value' => 2],
                    ['label' => 'Institute', 'value' => 3],
                ],
            ],
            // Translate the codes of the source system. Unknown codes are kept and normalized to 0 by the integer column.
            $importKey => [
                'field' => 'kind',
                'mapValues' => ['UNI' => 1, 'FAC' => 2, 'INS' => 3],
            ],
        ],
        'parent' => [
            'label' => 'Parent unit',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => '', 'value' => 0]],
                'foreign_table' => 'tx_exampleorganizations_unit',
                'default' => 0,
            ],
            // A reference to the same table. Root units are processed first; references to units that are
            // imported later in the same run are resolved after all rows have been written.
            $importKey => ['field' => 'parentId'],
        ],
        'contacts' => [
            'label' => 'Contact points',
            // No import configuration: the importer updates the relation count after each run
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_exampleorganizations_contact',
                'foreign_field' => 'unit',
            ],
        ],
    ],
];
