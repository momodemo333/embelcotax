-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

-- Belcotax data of a supplier (beneficiary of 281.50 forms)
CREATE TABLE llx_embelcotax_beneficiary (
  rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity integer DEFAULT 1 NOT NULL,
  fk_soc integer NOT NULL,
  subject varchar(8) DEFAULT '' NOT NULL,
  kind varchar(16) DEFAULT '' NOT NULL,
  rubric varchar(1) DEFAULT '' NOT NULL,
  only_mapped smallint DEFAULT 0 NOT NULL,
  ssin varchar(16) DEFAULT NULL,
  cbe varchar(16) DEFAULT NULL,
  tin varchar(32) DEFAULT NULL,
  firstname varchar(100) DEFAULT NULL,
  lastname varchar(100) DEFAULT NULL,
  street varchar(255) DEFAULT NULL,
  house_number varchar(20) DEFAULT NULL,
  box varchar(20) DEFAULT NULL,
  profession varchar(255) DEFAULT NULL,
  nature_c varchar(255) DEFAULT NULL,
  note text DEFAULT NULL,
  date_creation datetime DEFAULT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  fk_user_creat integer DEFAULT NULL,
  fk_user_modif integer DEFAULT NULL
) ENGINE=innodb;
