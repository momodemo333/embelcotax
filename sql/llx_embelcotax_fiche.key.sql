-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

ALTER TABLE llx_embelcotax_fiche ADD UNIQUE INDEX uk_embelcotax_fiche (fk_declaration, fk_soc);
ALTER TABLE llx_embelcotax_fiche ADD INDEX idx_embelcotax_fiche_soc (fk_soc);
