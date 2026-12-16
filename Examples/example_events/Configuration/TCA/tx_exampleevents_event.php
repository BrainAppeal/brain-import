<?php

declare(strict_types=1);

// The TCA key of the import definition (see Configuration/Services.yaml).
$importKey = 'event_import';

return [
    'ctrl' => [
        'title' => 'Event',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'enablecolumns' => ['disabled' => 'hidden'],
    ],
    // Table level import configuration
    $importKey => [
        'importGroupKey' => 'events',
        // Stable identifier of the remote record. Translations share the identifier of their default language record.
        'referenceUid' => 'external_id',
        // List endpoint /api/events and detail endpoint /api/events/{id}
        'apiEndpoint' => 'events',
        // The list endpoint only returns a summary. The details are loaded separately.
        'apiListItemContainsAllData' => false,
        // Remove events that are no longer part of a complete import.
        'deleteMissing' => true,
    ],
    'types' => [
        '0' => ['showitem' => 'sys_language_uid,l10n_parent,title,teaser,description,start_date,categories'],
    ],
    'columns' => [
        'sys_language_uid' => [
            'label' => 'Language',
            'config' => ['type' => 'language'],
            // Internal field added by the data collection for every requested language
            $importKey => ['field' => '_language_id'],
        ],
        'l10n_parent' => [
            'label' => 'Translation parent',
            'displayCond' => 'FIELD:sys_language_uid:>:0',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => '', 'value' => 0]],
                'foreign_table' => 'tx_exampleevents_event',
                'foreign_table_where' => 'AND {#tx_exampleevents_event}.{#sys_language_uid} = 0',
                'default' => 0,
            ],
            // No import configuration: the importer sets the translation parent itself.
        ],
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
        'teaser' => [
            'label' => 'Teaser',
            'config' => ['type' => 'text'],
            // Only part of the detail response
            $importKey => ['field' => 'teaser'],
        ],
        'description' => [
            'label' => 'Description',
            'config' => ['type' => 'text', 'enableRichtext' => true],
            // Clean up HTML for the rich text editor
            $importKey => ['field' => 'description', 'normalizer' => 'html_for_rte'],
        ],
        'start_date' => [
            'label' => 'Start',
            'config' => ['type' => 'datetime'],
            // ISO 8601 string to Unix timestamp
            $importKey => ['field' => 'startDate', 'normalizer' => 'datetime_to_tstamp'],
        ],
        'categories' => [
            'label' => 'Categories',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'tx_exampleevents_category',
                'MM' => 'tx_exampleevents_event_category_mm',
            ],
            // A list of remote category IDs. They are resolved via the "referenceUid" of the category table.
            $importKey => ['field' => 'categories'],
        ],
    ],
];
