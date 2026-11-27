-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

-- Audit trail of the declarations (computations, manual adjustments, validation, sending)
CREATE TABLE llx_embelcotax_log (
  rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity integer DEFAULT 1 NOT NULL,
  fk_declaration integer NOT NULL,
  fk_fiche integer DEFAULT NULL,
  action varchar(32) NOT NULL,
  message text DEFAULT NULL,
  fk_user integer DEFAULT NULL,
  datec datetime NOT NULL
) ENGINE=innodb;
