# Development and testing

## Fake Zoho Books

`Elcreator\aZoho\Testing\FakeZohoBooks` is a stateful fake of Zoho Accounts and the Zoho Books API. It runs
in-process for tests or over HTTP for the demo, and keeps a call journal and supports fault injection. See
[zoho-api-notes.md](zoho-api-notes.md) for what it implements and which details still need checking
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

See [CONTRIBUTING.md](../CONTRIBUTING.md) before you send a change, and [SECURITY.md](../SECURITY.md) to report a
vulnerability.
