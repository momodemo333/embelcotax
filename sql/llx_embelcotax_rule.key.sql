-- Copyright (C) 2026 E-dem SRL <support@e-dem.com>
-- GPL v3 or later. Table of the module emBelcotax (Belcotax 281.50).

ALTER TABLE llx_embelcotax_rule ADD UNIQUE INDEX uk_embelcotax_rule (entity, rule_type, rule_value);
