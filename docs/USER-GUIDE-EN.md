# emBelcotax — user guide

> emBelcotax helps you prepare 281.50 forms; you and your accountant remain
> responsible for the declaration. Not affiliated with the FPS Finance.

## 1. Setup (once)

*Setup → Modules → emBelcotax* (or *Billing → Belcotax 281.50 → Setup*).

- **Debtor**: your company. Name, **BCE number** (derived from the Belgian VAT
  number of the company when empty), street, number, box, postcode, town,
  country. A debtor who is a natural person gives their national number.
- **Contact person**: e-mail and language (fr, nl or de) are **required**;
  phone in international format accepted.
- **Computation**: threshold (EUR 250 by default); option "only lines matching
  a rule".
- **File**: key prefix (unique for your company: do not change it after a first
  sending), schema id, forced country codes.
- Tab **Rubric rules**: accounting account prefix or product/service category →
  rubric. Proposed at installation: 61320 → a) commissions, 61321 → b) fees.
- Permissions: read, edit, declare, setup and **sensitive data** (national
  number visible and editable only with this permission; downloading the
  Belcotax file requires "declare" and "sensitive data"). Forms also follow
  the Dolibarr third party permissions.
- Without default rubric nor rule, the invoices of a subject supplier are
  signalled "lines without rubric" and block the validation.

## 2. Qualify the suppliers

*Billing → Belcotax 281.50 → Beneficiaries to qualify*.

The list shows the suppliers with validated invoices in the year, with signals:
no VAT number, no VAT charged, outside the EU/EEA, 281.50 account or category,
private individual. Reminder: **no form** is due when a regular VAT invoice was
issued by a VAT-registered supplier established in the EU, Norway, Iceland or
Liechtenstein. Tick the suppliers and mark them "subject" or "not subject".

Then complete the **Belcotax tab** of the third party: kind (natural person or
organisation, otherwise derived from the third party type), national number or
BCE number, first and last name (natural person), street / number / box when
the address of the third party is a single block, profession (fees), nature of
the benefits (rubric c), default rubric. Checks are shown at the bottom of the
tab.

## 3. Declaration of the year

*Billing → Belcotax 281.50*, choose the year, **Create the declaration**.

For each subject beneficiary: rubrics a) to d) (VAT excluded, credit notes
deducted; VAT included for benefits in kind), total e), amount paid in the
year g). Invoices retained are those whose **invoice date** is in the year; the
amount paid includes the payments of the year, also for invoices of other
years. A form is declared only when its total exceeds the threshold (unless
inclusion is forced).

Click a beneficiary to see the invoice lines retained, adjust an amount
(**reason required**, history kept), force or exclude the form, add a comment
(zone 2099). **Recompute** reads the invoices again without overwriting the
adjusted amounts.

## 4. Validate, upload, record the sending

**Validate and produce the file**: blocking anomalies are listed
(identification, debtor address, contact e-mail…). Validation freezes the
beneficiary data and produces `belcotax-28150-<year>-….jsonl`, checked against
the official schemas, with its SHA-256 fingerprint.

Upload the file on Belcotax-on-web (try the **test module** first), then **Mark
as sent** with the reference of the sending.

Exports: control CSV, PDF summary (replaces the former 325.50 summary, which no
longer exists in Belcotax-on-web 2.0), PDF copy of each form for the
beneficiary.

## 5. Correct a sent declaration

**Reopen to correct**, change, then validate again. Two files are produced: the
full file and a **corrective file** that only holds the forms changed since the
last sending (same key: Belcotax replaces the form) and deletion lines for the
forms excluded. Upload either one. Files are no longer accepted after
30 September of the third year following the income year.

## 6. Calendar

Income 2026: filing at the latest on **29 June 2027**; Belcotax-on-web 2.0 opens
in February 2027. Only JSON Lines files are accepted for income 2026.
