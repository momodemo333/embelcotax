# Changelog

## 1.0.1 — 2026-11-30

The update check now sends anonymous statistics (version of the module, of
Dolibarr and of PHP, installation identifier hashed one way, not reversible).
The version file moves from GitHub to e-dem.com. No other change.

## 1.0.0 — 2026-11-27

First public release (GPL v3).

- 281.50 forms prepared from Dolibarr supplier invoices: rubrics a) commissions,
  b) fees, c) benefits in kind (VAT included), d) expenses; VAT excluded, credit
  notes deducted (a discount coming from a credit note is not deducted twice),
  amounts never negative, amount actually paid in the year (zone 2065, nil
  mention 2031), EUR 250 threshold.
- Beneficiaries to qualify: signals (no VAT number, no VAT charged, outside the
  EU/EEA, 281.50 account or category, private individual) and bulk decision.
- Belcotax tab on third parties: kind, national register number (dedicated
  permission, masked otherwise), BCE number, foreign tax number, profession,
  default rubric, split address.
- Modulo 97 checks of national and BCE numbers; minimal data per role.
- Rubric rules by accounting account prefix or product category (61320 → a and
  61321 → b proposed at installation).
- Yearly declaration with traced manual adjustments, forced inclusion or
  exclusion, validation with frozen snapshot, JSON Lines file for
  Belcotax-on-web 2.0 checked against the official schemas (income 2026,
  pre-opening version of November 2026), SHA-256, sending reference, reopening
  and corrective file (changed forms + deletions).
- CSV export, PDF summary, PDF copy of each form.
- French, Dutch and English.
