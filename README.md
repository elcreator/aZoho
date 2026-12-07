# aZoho

Zoho Books accounting for Evolution CMS shops, built on the aFina integration
kernel: invoices, customer payments and credit notes exported from your orders, with Zoho status read back.

> **Status: early development.** This is the package skeleton: configuration, database tables, permissions and a
> fake Zoho Books server for tests. Connecting to Zoho and exporting documents follow in later steps. Nothing here
> is ready for production use yet.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.9+
- the aFina kernel (`elcreator/afina`)

Optional, never required: sCommerce (the order source, through the aFina sCommerce adapter, needs PHP 8.4), sTask
(task UI only) and eMCP (read-only tools for AI agents).

## Installation

aZoho is a Composer package that you install into an Evolution CMS core next to aFina. Its service provider
registers itself through Laravel package discovery. Public defaults live in `config/aZoho.php` and are merged under
`cms.settings.aZoho`. Override them in `core/custom/config/cms/settings/aZoho.php`.

Secrets never go into configuration files. OAuth client credentials come from the manager UI, the encrypted
connection store or the environment variables `AZOHO_CLIENT_ID` and `AZOHO_CLIENT_SECRET`.

The migrations add three tables of their own (`azoho_documents`, `azoho_oauth_states` and `azoho_rate_windows`), all
derivable or short-lived. They also add the manager permissions `azoho_view` and `azoho_manage`, granted to the
Administrator role.

## Fake Zoho Books

`Elcreator\aZoho\Testing\FakeZohoBooks` is a stateful fake of Zoho Accounts and the Zoho Books API. It runs
in-process for tests or over HTTP for the demo, and keeps a call journal and supports fault injection. See
[docs/zoho-api-notes.md](docs/zoho-api-notes.md) for what it implements and which details still need checking
against a real Zoho organization.

## Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS 3.5.x checkout that
has its dev dependencies installed, including Pest 4, and loads aFina from source. Never run Composer inside that CMS
checkout. The suite runs on PHP 8.3 and 8.4.

```sh
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core \
    php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

`AFINA_PATH_TEST` defaults to a sibling `aFina/` checkout. Tests use an in-memory SQLite database built from the real
aFina and aZoho migrations. They never call Zoho.

See [CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)
