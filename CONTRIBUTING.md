# Contributing to Press by C

We welcome bug reports, documentation fixes, tests, and code changes. If you’re planning a large change, open an issue first so we can discuss the approach.

## Report a bug

Search [existing issues](https://github.com/aioneris/press/issues) for the same problem. If you open a new issue, include the steps to reproduce it, what you expected, what happened, and the version or commit you tested. Mention your browser for display issues.

Remove credentials, personal data, and private site content from logs and screenshots. If you find a security vulnerability, don’t open an issue. Report it privately as described in the [security policy](SECURITY.md).

## Set up your development environment

1. Fork the repository and clone your fork.
2. Follow the [Laravel Sail quick start](README.md#quick-start-with-laravel-sail) from the project root, starting at `cp .env.example .env`. You’ll need PHP 8.3+, Composer, and Docker.
3. Leave the Vite development server running. In another terminal, create a branch for your change with `git switch -c fix/short-description`.

The Laravel application lives in `app/` and the frontend in `resources/js/`. Edit Press AI in `packages/press-ai/`. Composer links that directory into the application.

## Test your changes

For a bug fix, add a test that reproduces the problem and verify that it passes after the fix. Put application tests in `tests/Unit/` or `tests/Feature/` and Press AI tests in `packages/press-ai/tests/`.

Run a single file or the Press AI suite while developing. For example, from the project root with Sail running, use

```bash
./vendor/bin/sail pest tests/Feature/BrandingTest.php
./vendor/bin/sail pest --testsuite=PressAi
```

Before submitting code, run the checks relevant to your changes. These commands check formatting and linting without rewriting your files.

```bash
./vendor/bin/sail pint --test
./vendor/bin/sail composer analyse
./vendor/bin/sail npm run format:check
./vendor/bin/sail npx eslint .
./vendor/bin/sail npm run types
```

To check the production build and run the default test suites, stop the Vite development server and run

```bash
./vendor/bin/sail npm run build
./vendor/bin/sail artisan config:clear
./vendor/bin/sail pest
```

The default run covers Unit, Feature, and PressAi. Browser tests require Playwright and run separately with `./vendor/bin/sail pest --testsuite=Browser` in a Playwright-enabled environment.

## Open a pull request

- Keep the change focused and leave out unrelated formatting or generated files.
- Explain the problem, describe the change, and link any related issue.
- List the checks you ran and any steps reviewers need to reproduce the result.
- Include before-and-after screenshots for visible changes. Update the documentation if setup or usage changes.

## License

By submitting a contribution, you agree to license it under the same [GNU Affero General Public License v3.0 only](LICENSE.md) as Press by C.
