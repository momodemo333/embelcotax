-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

-- One 281.50 form per beneficiary and per year
CREATE TABLE llx_embelcotax_fiche (
  rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity integer DEFAULT 1 NOT NULL,
  fk_declaration integer NOT NULL,
  fk_soc integer NOT NULL,
  fiche_key varchar(255) NOT NULL,
  seq integer DEFAULT 0 NOT NULL,
  include_mode varchar(8) DEFAULT 'auto' NOT NULL,
  included smallint DEFAULT 0 NOT NULL,
  computed_a double(24,8) DEFAULT 0,
  computed_b double(24,8) DEFAULT 0,
  computed_c double(24,8) DEFAULT 0,
  computed_d double(24,8) DEFAULT 0,
  computed_paid double(24,8) DEFAULT 0,
  manual smallint DEFAULT 0 NOT NULL,
  amount_a double(24,8) DEFAULT 0,
  amount_b double(24,8) DEFAULT 0,
  amount_c double(24,8) DEFAULT 0,
  amount_d double(24,8) DEFAULT 0,
  amount_paid double(24,8) DEFAULT 0,
  nature_c varchar(255) DEFAULT NULL,
  comment varchar(255) DEFAULT NULL,
  adjust_note text DEFAULT NULL,
  fk_user_adjust integer DEFAULT NULL,
  date_adjust datetime DEFAULT NULL,
  alerts text DEFAULT NULL,
  anomalies text DEFAULT NULL,
  lines_json mediumtext DEFAULT NULL,
  snapshot mediumtext DEFAULT NULL,
  sent_json mediumtext DEFAULT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
