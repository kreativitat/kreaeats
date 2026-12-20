-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License,
-- or (at your option) any later version.

CREATE TABLE IF NOT EXISTS llx_kreaeats_store (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 store_uuid varchar(36) NOT NULL,
 label varchar(128) NOT NULL,
 fk_account integer NOT NULL,
 fk_supplier integer NOT NULL,
 currency_code varchar(3) NOT NULL,
 UNIQUE KEY uk_ke_store_uuid (store_uuid),
 UNIQUE KEY uk_ke_store_parent (rowid,entity),
 KEY idx_ke_store_entity (entity)
) ENGINE=innodb;

CREATE TABLE IF NOT EXISTS llx_kreaeats_batch (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 fk_store integer NOT NULL,
 report_id varchar(100) NOT NULL,
 section_id varchar(100) NOT NULL,
 source_hash varchar(64) NOT NULL,
 date_start date NOT NULL,
 date_end date NOT NULL,
 mapping_json text NOT NULL,
 superseded_by integer NOT NULL DEFAULT 0,
 fk_user_author integer NOT NULL,
 datec datetime NOT NULL,
 UNIQUE KEY uk_ke_batch (entity, report_id, section_id),
 UNIQUE KEY uk_ke_batch_parent (rowid,fk_store,entity),
 KEY idx_ke_batch_store (entity, fk_store),
 FOREIGN KEY (fk_store,entity) REFERENCES llx_kreaeats_store (rowid,entity)
) ENGINE=innodb;

CREATE TABLE IF NOT EXISTS llx_kreaeats_settlement (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 fk_batch integer NOT NULL,
 fk_store integer NOT NULL,
 payout_ref varchar(190) NOT NULL,
 gross bigint NOT NULL,
 fees bigint NOT NULL,
 adjustments bigint NOT NULL,
 net bigint NOT NULL,
 evidence_json mediumtext NOT NULL,
 review_note text,
 KEY idx_ke_settlement_store (entity, fk_store),
 UNIQUE KEY uk_ke_settlement_parent (rowid,entity),
 KEY idx_ke_settlement_batch (entity, fk_batch),
 FOREIGN KEY (fk_batch,fk_store,entity) REFERENCES llx_kreaeats_batch (rowid,fk_store,entity)
) ENGINE=innodb;

CREATE TABLE IF NOT EXISTS llx_kreaeats_link (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 fk_settlement integer NOT NULL,
 kind varchar(8) NOT NULL,
 source_row integer NOT NULL DEFAULT 0,
 request_key varchar(32) NOT NULL,
 fk_target integer NOT NULL,
 amount bigint NOT NULL,
 snapshot_json text NOT NULL,
 reason varchar(1000) NOT NULL,
 fk_user_author integer NOT NULL,
 datec datetime NOT NULL,
 active smallint NOT NULL DEFAULT 1,
 UNIQUE KEY uk_ke_link_request (entity,request_key),
 KEY idx_ke_link_target (entity, kind, fk_target, active),
 KEY idx_ke_link_settlement (entity, fk_settlement, active),
 FOREIGN KEY (fk_settlement,entity) REFERENCES llx_kreaeats_settlement (rowid,entity)
) ENGINE=innodb;

CREATE TABLE IF NOT EXISTS llx_kreaeats_audit (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 fk_settlement integer NOT NULL,
 fk_user_author integer NOT NULL,
 event varchar(16) NOT NULL,
 detail text NOT NULL,
 datec datetime NOT NULL,
 KEY idx_ke_audit (entity, fk_settlement),
 FOREIGN KEY (fk_settlement,entity) REFERENCES llx_kreaeats_settlement (rowid,entity)
) ENGINE=innodb;

CREATE TABLE IF NOT EXISTS llx_kreaeats_dispute (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer NOT NULL,
 fk_settlement integer NOT NULL,
 source_row integer NOT NULL,
 revision integer NOT NULL,
 dispute_status varchar(16) NOT NULL,
 note varchar(1000),
 contested_at datetime,
 external_dispute_id varchar(190),
 fk_user_author integer NOT NULL,
 recorded_utc datetime NOT NULL,
 UNIQUE KEY uk_ke_dispute_revision (entity,fk_settlement,source_row,revision),
 FOREIGN KEY (fk_settlement,entity) REFERENCES llx_kreaeats_settlement (rowid,entity)
) ENGINE=innodb;
