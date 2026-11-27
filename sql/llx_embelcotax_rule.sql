-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

-- Rubric of supplier invoice lines by accounting account prefix or product category
CREATE TABLE llx_embelcotax_rule (
  rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity integer DEFAULT 1 NOT NULL,
  rule_type varchar(16) NOT NULL,
  rule_value varchar(64) NOT NULL,
  rubric varchar(1) NOT NULL,
  date_creation datetime DEFAULT NULL,
  fk_user_creat integer DEFAULT NULL
) ENGINE=innodb;
