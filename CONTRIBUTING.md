# Contributing

Thanks for helping. Please read this before opening a pull request.

## Developer Certificate of Origin

This project uses the [Developer Certificate of Origin 1.1](https://developercertificate.org/) (DCO) instead of a
contributor licence agreement. Every commit must be signed off. A sign-off certifies that you wrote the change, or
otherwise have the right to submit it, under the project's licence (GPL-3.0-or-later):

```
Signed-off-by: Your Name <you@example.com>
```

`git commit -s` adds the line for you. Use your real name. Pull requests with unsigned commits cannot be merged.

## Ground rules

- Use English in code, comments and commit messages. Commit messages say *why*.
- Every PHP file starts with `// SPDX-License-Identifier: GPL-3.0-or-later` (a test enforces it).
- User-visible text goes through `aZoho::global.*` keys. Only `lang/en/global.php` is edited by hand; the other
  locales are produced from it in a separate translation pass.
- Never add secrets, real credentials, tokens, organization ids, customer data or payment data to code, fixtures,
  docs or issues. Use invented values. Tests never call Zoho: they run against the fake server in `src/Testing`.
- The package must install and run without sCommerce or any Finance provider. Optional integrations load only
  after a capability check.
- Production code must run on PHP 8.3.

## Tests

Every change comes with tests. See the "Development" section of [README.md](README.md) for how to run the suite
against a borrowed Evolution CMS core, and never run Composer inside that CMS checkout.

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md), not in a public issue or pull
request.
