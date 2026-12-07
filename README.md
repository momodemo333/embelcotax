# emBelcotax — Belgian 281.50 forms for Dolibarr

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-%E2%89%A5%2021-brightgreen.svg)](https://www.dolibarr.org)
[![Latest release](https://img.shields.io/github/v/release/momodemo333/embelcotax)](https://github.com/momodemo333/embelcotax/releases/latest)

**emBelcotax** prepares the Belgian **281.50 tax forms** (commissions, fees,
benefits in kind and expenses paid to non-employees) from the supplier invoices
of Dolibarr, and produces the **JSON Lines file accepted by Belcotax-on-web 2.0**
for income year 2026 and later. Free and open source (GPL v3).

*Français : voir [README.fr.md](README.fr.md).*

> **Nederlands** — emBelcotax bereidt de Belgische **fiches 281.50** (commissies,
> erelonen, voordelen van alle aard en kosten betaald aan niet-werknemers) voor
> vanuit de aankoopfacturen van Dolibarr en maakt het **JSON Lines-bestand voor
> Belcotax-on-web 2.0** aan (inkomsten 2026 en later). Verkrijgers worden
> leverancier per leverancier geselecteerd, bedragen per rubriek berekend
> (creditnota's afgetrokken, btw uitgesloten behalve voor voordelen van alle aard),
> met drempel van 250 EUR, gecontroleerde identificatienummers (rijksregister,
> KBO) en volledige interface in het Nederlands, Frans en Engels. Gratis en open
> source (GPL v3).

## Why

From income year 2026, Belcotax-on-web no longer accepts XML: forms are filed
as **JSON Lines** files (or through an API). The 325.50 summary and its control
totals disappear. emBelcotax follows the official JSON schemas published by the
FPS Finance and checks every file against them before you upload it.

A 281.50 form is **not** due when a regular VAT invoice was issued by a
VAT-registered supplier established in the EU, Norway, Iceland or
Liechtenstein (art. 57, al. 3, CIR 92), nor when the total per beneficiary does
not exceed **EUR 250 per year**. Most supplier invoices of a Dolibarr instance
are therefore out of scope: the heart of the module is helping you **select the
beneficiaries that really need a form** (exempt professions such as doctors or
insurance intermediaries, non VAT-registered persons, suppliers outside the
EEA, benefits in kind given to self-employed people…), then computing their
amounts.

## Features

- **Beneficiaries to qualify**: suppliers with invoices in the year, with
  signals (no VAT number, no VAT charged, outside the EU/EEA, account or
  category of a 281.50 rubric, private individual) and bulk decision
  "subject / not subject". The decision always stays human.
- **Belcotax tab on the third party**: natural person or organisation,
  national register number (sensitive data, dedicated permission, masked
  otherwise), BCE/KBO number (derived from the Belgian VAT number), foreign tax
  number, profession, default rubric, street / number / box.
- **Identifier checks**: modulo 97 of the national number (born before and
  after 2000, bis numbers) and of the BCE number, minimal data required by
  Belcotax for the debtor and each beneficiary.
- **Rubric rules** by accounting account prefix (Belgian chart: 61320
  commissions → a, 61321 fees → b, proposed at installation) or by
  product/service category; default rubric per supplier otherwise.
- **Yearly declaration**: amounts per rubric a) commissions, b) fees, c)
  benefits in kind (VAT included), d) expenses — VAT excluded, credit notes
  deducted, never negative; amount actually paid in the year (zone 2065,
  "nil" mention when nothing was paid), EUR 250 threshold (configurable),
  click-through to the supplier invoice lines behind each amount.
- **Traced manual adjustments** (reason required, history kept), forced
  inclusion or exclusion of a form.
- **Validation**: blocking anomalies, frozen snapshot of the beneficiary data,
  `.jsonl` file checked against the **official JSON schemas shipped in the
  module**, SHA-256 fingerprint.
- **Sending and correction**: record the Belcotax-on-web reference; reopen a
  sent declaration, and the next validation also produces a **corrective file**
  with only the changed forms (same key = replacement) and deletion lines.
- **Control exports**: CSV, PDF summary (replaces the former 325.50), PDF copy
  of each form for the beneficiary.
- French, Dutch and English; permissions; multi-company (one declaration per
  entity).

## Screenshots

| Yearly declaration | Beneficiaries to qualify |
|---|---|
| ![Declaration](docs/screenshots/declaration.png) | ![Candidates](docs/screenshots/candidates.png) |

| Form detail and adjustment | Belcotax tab of a supplier |
|---|---|
| ![Form](docs/screenshots/fiche.png) | ![Beneficiary](docs/screenshots/beneficiary.png) |

## Installation

Requirements: Dolibarr ≥ 21 (tested on 23), PHP ≥ 8.1, MySQL or MariaDB,
modules *Third parties* and *Suppliers* enabled.

1. Download `module_embelcotax-x.y.z.zip` from the
   [latest release](https://github.com/momodemo333/embelcotax/releases/latest)
   and install it from *Home → Setup → Modules → Deploy/install external
   module*, or unzip it into `htdocs/custom/` (folder `embelcotax`).
   With Git: `git clone https://github.com/momodemo333/embelcotax.git htdocs/custom/embelcotax`.
   Prefer the zip in production: a clone also puts `.git/` and `tests/` under
   the web root (`tests/` is closed by a `.htaccess` on Apache; close `.git/`
   in your web server configuration).
2. Enable **emBelcotax** in *Setup → Modules* (Financial modules).
3. Open the setup: debtor (your company: name, BCE number, address) and
   contact person (e-mail and language are required by Belcotax).
4. Give the permissions to the users concerned (read, edit, declare, setup,
   sensitive data). The forms and the Belcotax tab also follow the third party
   permissions of Dolibarr (read third parties, and "see all third parties" for
   users limited to their own customers). Downloading the Belcotax file
   requires both "declare" and "sensitive data", since it holds national
   numbers in clear.

Then follow *Billing → Belcotax 281.50*: qualify your suppliers, create the
declaration of the year, check, validate, upload the file on
[Belcotax-on-web](https://finances.belgium.be/fr/E-services/Belcotaxonweb) and
record the sending. See the [user guide](docs/USER-GUIDE-EN.md)
([FR](docs/USER-GUIDE.md)).

## Known limitations

- **Provisional official schemas.** The JSON schemas for income year 2026 are
  the FPS "pre-opening" version (November 2026); the final brochure is
  announced for December 2026 and Belcotax-on-web 2.0 opens in February 2027.
  The schema id is configurable and a module update will follow any change.
- **No real filing test yet.** Files are checked locally against the official
  schemas (and cross-checked with a reference JSON Schema validator), not
  against the Belcotax-on-web test environment, which requires an eID login.
  Upload your file in the Belcotax-on-web **test module** first.
- Zone 2205 ("cancels and replaces") is off by default: resending a form with
  the same key already replaces it, and the FPS has not documented when 2205
  is expected.
- The 3-digit country codes come from annex 1 of the Belcotax 2025 brochure
  (historical duplicates removed); missing or disputed codes can be forced in
  the setup.
- A form relates to the year of the **invoice date**; deferred items, expense
  reports and miscellaneous payments are not read: adjust the form by hand.
  Abandoned supplier invoices are ignored.
- The amount paid (zone 2065) is brought back to the declared basis pro rata of
  each invoice; check it on invoices with several VAT rates or deposits.
- Other forms (281.30 non-residents, 281.45 copyright…), XML for income ≤ 2025
  and filing through the Belcotax API are not covered.
- The treatment of companies established outside the EEA (e.g. software
  subscriptions) is to be confirmed with your accountant.

## Privacy

The module makes no network call of its own. When Dolibarr checks for updates
(Setup > Modules > "Check for updates", or on its own when
`CHECKLASTVERSION_EXTERNALMODULE` is enabled), it reads the latest version from
e-dem.com. Since version 1.0.1, this update check sends anonymous statistics: the
version of the module, of Dolibarr and of PHP (major.minor), production or
development mode, and an installation identifier hashed one way (SHA-256 of the
`instance_unique_id` of Dolibarr, which never leaves your server). No company
name, e-mail, address of your Dolibarr, host name or path is sent, and e-dem.com
keeps only a shortened IP prefix. Nothing is sent outside an update check. See
the [privacy policy of e-dem.com](https://www.e-dem.com/en/politique-confidentialite).

## Disclaimer

emBelcotax helps you prepare your 281.50 forms. **You and your accountant
remain responsible** for the choice of beneficiaries, the amounts and the
filing. The module is not affiliated with, nor endorsed by, the Belgian FPS
Finance. Provided without warranty (GPL v3, sections 15–16).

## Development

```bash
composer install
make lint
make test                      # PHPUnit, pure rules (no database)
php tests/Integration/run_integration.php --rollback   # inside the Dolibarr container; database left unchanged
make build-release             # zip in dist/
```

Contributions are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Security
issues: [SECURITY.md](SECURITY.md).

## Author and support

**Morgan Demoulin — [E-dem](https://www.e-dem.com)**, Dolibarr integrator in
Belgium. Product page: <https://www.e-dem.com/en/produits/embelcotax>
([FR](https://www.e-dem.com/fr/produits/embelcotax)). Commercial support,
installation and adaptations are available through E-dem.

License: [GPL-3.0-or-later](LICENSE).
