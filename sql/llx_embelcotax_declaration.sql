-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

-- Yearly 281.50 declaration (replaces the 325.50 summary)
CREATE TABLE llx_embelcotax_declaration (
  rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity integer DEFAULT 1 NOT NULL,
  year integer NOT NULL,
  status smallint DEFAULT 0 NOT NULL,
  date_creation datetime DEFAULT NULL,
  date_compute datetime DEFAULT NULL,
  date_valid datetime DEFAULT NULL,
  fk_user_valid integer DEFAULT NULL,
  date_sent date DEFAULT NULL,
  fk_user_sent integer DEFAULT NULL,
  sent_ref varchar(128) DEFAULT NULL,
  nb_sent integer DEFAULT 0 NOT NULL,
  file_name varchar(255) DEFAULT NULL,
  file_hash varchar(64) DEFAULT NULL,
  file_corrective varchar(255) DEFAULT NULL,
  file_corrective_hash varchar(64) DEFAULT NULL,
  nb_fiches integer DEFAULT 0 NOT NULL,
  total double(24,8) DEFAULT 0,
  note text DEFAULT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  fk_user_creat integer DEFAULT NULL
) ENGINE=innodb;
