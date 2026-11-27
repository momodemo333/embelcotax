-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

ALTER TABLE llx_embelcotax_log ADD INDEX idx_embelcotax_log_decl (fk_declaration);
