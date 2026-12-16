#
# Organization units form a tree. The external ID is a string, e.g. "U-10".
#
CREATE TABLE tx_exampleorganizations_unit (
    external_id varchar(32) DEFAULT '' NOT NULL,
    title varchar(255) DEFAULT '' NOT NULL,
    slug varchar(2048) DEFAULT '' NOT NULL,
    unit_type tinyint(4) unsigned DEFAULT '0' NOT NULL,
    parent int(10) unsigned DEFAULT '0' NOT NULL,
    contacts int(10) unsigned DEFAULT '0' NOT NULL,
    data_hash varchar(128) DEFAULT '' NOT NULL,

    UNIQUE KEY external_id (pid,external_id)
);

#
# Contact points are nested inside the units in the source data. They are imported as child records.
#
CREATE TABLE tx_exampleorganizations_contact (
    external_id varchar(64) DEFAULT '' NOT NULL,
    unit int(10) unsigned DEFAULT '0' NOT NULL,
    title varchar(255) DEFAULT '' NOT NULL,
    room varchar(32) DEFAULT '' NOT NULL,
    email varchar(255) DEFAULT '' NOT NULL,
    data_hash varchar(128) DEFAULT '' NOT NULL,

    UNIQUE KEY external_id (pid,external_id)
);

CREATE TABLE tx_exampleorganizations_import (
    uid int(11) NOT NULL auto_increment,
    pid int(10) unsigned DEFAULT '0' NOT NULL,
    tstamp int(11) unsigned DEFAULT '0' NOT NULL,
    crdate int(11) unsigned DEFAULT '0' NOT NULL,
    deleted smallint(5) unsigned DEFAULT '0' NOT NULL,
    hidden smallint(5) unsigned DEFAULT '0' NOT NULL,
    running tinyint(4) DEFAULT '0' NOT NULL,
    import_start int(11) DEFAULT '0' NOT NULL,
    import_end int(11) DEFAULT '0' NOT NULL,
    import_source varchar(64) NOT NULL DEFAULT '',
    total_row_count int(10) unsigned DEFAULT '0' NOT NULL,
    full_loaded_row_count int(10) unsigned DEFAULT '0' NOT NULL,
    imported_row_count int(10) unsigned NOT NULL,
    skipped_row_count int(10) unsigned DEFAULT '0' NOT NULL,
    import_limit int(10) unsigned NOT NULL,
    import_source_modified_at int(11) DEFAULT '0' NOT NULL,
    first_import_done smallint(5) unsigned DEFAULT '0' NOT NULL,

    KEY first_import_done (first_import_done),
    PRIMARY KEY (uid)
);

CREATE TABLE tx_exampleorganizations_import_row (
    uid int(11) NOT NULL auto_increment,
    pid int(11) DEFAULT '0' NOT NULL,
    tstamp int(11) DEFAULT '0' NOT NULL,
    crdate int(11) DEFAULT '0' NOT NULL,
    deleted tinyint(4) DEFAULT '0' NOT NULL,
    import_id int(11) DEFAULT '0' NOT NULL,
    import_data mediumtext,
    source_type varchar(128) DEFAULT '0' NOT NULL,
    source_record_identifier varchar(64) DEFAULT '0' NOT NULL,
    source_record_uid int(11) DEFAULT '0' NOT NULL,
    target_record_uid int(11) DEFAULT '0' NOT NULL,
    data_fully_loaded tinyint(4) DEFAULT '0' NOT NULL,
    data_processed tinyint(4) DEFAULT '0' NOT NULL,
    files_processed tinyint(4) DEFAULT '0' NOT NULL,
    import_skipped tinyint(4) DEFAULT '0' NOT NULL,
    data_hash varchar(128) NOT NULL DEFAULT '',
    last_updated int(11) DEFAULT '0' NOT NULL,
    priority smallint unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    KEY idx_target_record (source_type, target_record_uid),
    KEY idx_import_id (import_id),
    KEY idx_data_hash (data_hash),
    KEY idx_source_record (source_type, source_record_uid),
    KEY idx_source_record_str (source_type, source_record_identifier),
    KEY idx_import_source_type (import_id, source_type),
    KEY idx_import_skipped_data_processed (import_id, import_skipped, data_processed),
    KEY idx_import_skipped_files_processed (import_id, import_skipped, files_processed),
    KEY idx_skip_by_hash_lookup (import_id, source_type, source_record_uid, data_hash)
);
