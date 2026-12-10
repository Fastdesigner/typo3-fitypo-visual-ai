CREATE TABLE tx_fitypo_analysis (
    uid int unsigned NOT NULL AUTO_INCREMENT,
    reference_uid int unsigned DEFAULT 0 NOT NULL,
    owner_uid int unsigned DEFAULT 0 NOT NULL,
    page_uid int unsigned DEFAULT 0 NOT NULL,
    request_key varchar(48) DEFAULT '' NOT NULL,
    state varchar(20) DEFAULT 'queued' NOT NULL,
    run_id varchar(32) DEFAULT '' NOT NULL,
    context_json text,
    source_alt text,
    result_text text,
    result_tags text,
    changed_at int unsigned DEFAULT 0 NOT NULL,
    PRIMARY KEY (uid),
    UNIQUE KEY analysis_request (request_key),
    KEY analysis_queue (state, uid),
    KEY analysis_owner (owner_uid, page_uid, uid)
);

CREATE TABLE tx_fitypo_compress (
    uid int unsigned NOT NULL AUTO_INCREMENT,
    owner_uid int unsigned DEFAULT 0 NOT NULL,
    page_uid int unsigned DEFAULT 0 NOT NULL,
    source_uid int unsigned DEFAULT 0 NOT NULL,
    processed_uid int unsigned DEFAULT 0 NOT NULL,
    output_uid int unsigned DEFAULT 0 NOT NULL,
    source_hash varchar(64) DEFAULT '' NOT NULL,
    source_size int unsigned DEFAULT 0 NOT NULL,
    output_size int unsigned DEFAULT 0 NOT NULL,
    state varchar(20) DEFAULT 'queued' NOT NULL,
    changed_at int unsigned DEFAULT 0 NOT NULL,
    PRIMARY KEY (uid),
    UNIQUE KEY compression_source (owner_uid, page_uid, source_uid, processed_uid, source_hash),
    KEY compression_variant (source_uid, processed_uid),
    KEY compression_queue (state, uid)
);
