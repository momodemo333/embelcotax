# Contributing to emBelcotax

Thanks for your interest! Bug reports, corrections of the legal rules or of the
Belcotax format, translations and pull requests are welcome.

- **Bugs**: open an issue with your Dolibarr and PHP versions, the steps to
  reproduce, what you expected and what happened. **Never paste real data**
  (national numbers, names, amounts of real beneficiaries).
- **Legal rules / Belcotax format**: cite the official source (FPS Finance
  notice, Belcotax-on-web brochure, JSON schema, feedback file of
  Belcotax-on-web) for any change.
- **Pull requests**: one topic per PR; follow the Dolibarr coding style (tabs,
  `dol_include_once`, `$langs->trans()` with keys in the three language files
  `fr_FR`, `en_US`, `nl_NL`); add or update tests.

Before submitting:

```bash
composer install
make lint
php vendor/bin/phpunit -c phpunit.xml.dist
# on a test Dolibarr instance with the module enabled (database left unchanged):
php tests/Integration/run_integration.php --rollback
```

Version bumps touch four places together: `$this->version` in
`core/modules/modEmbelcotax.class.php`, `EmbelcotaxMigrations::MODULE_VERSION`,
the version literal in `ActionsEmbelcotax::printCommonFooter()`, and `VERSION`
(plus `CHANGELOG.md`). `make build-release` refuses to build when they differ.

New official schemas go in `schemas/<income year>/` (one file per schema, as
published by the FPS) with a test of the official examples.

By contributing, you agree that your contribution is licensed under the
GPL-3.0-or-later.
