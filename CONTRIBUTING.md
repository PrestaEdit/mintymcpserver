# Contributing

Issues and pull requests are welcome.

## Before you start

For anything bigger than a small fix, open an issue first to discuss the change.

## Local setup

```bash
cp .env.example .env   # fill in the passwords
docker compose up -d   # PrestaShop 9.2 + MariaDB, module mounted from this folder
composer install
```

The shop runs on http://localhost:8395 (back office under `/admin-dev`).

## Checks

Every pull request must pass:

```bash
composer lint      # PHP CS Fixer (PSR-12, strict types)
composer test      # PHPUnit
composer phpstan   # needs _PS_ROOT_DIR_=<path to a PrestaShop 9 install>; on PrestaShop 8: composer phpstan -- -c phpstan-ps8.neon
python3 bin/build-tool-catalog.py --check
```

- `declare(strict_types=1);` in every PHP file, typed properties, parameters and return types.
- Writes go through PrestaShop ObjectModels so validation and `actionObject*` hooks run as in the back office.
- Every new tool declares its rights and is described in `docs/tool-catalog.json`; then run `python3 bin/build-tool-catalog.py` to regenerate the documentation.
- `vendor/` is committed with production dependencies only: after adding, renaming or removing a class, run `composer build-vendor`.
- Add or update unit tests for any behaviour change.

## License

By contributing, you agree that your contributions are licensed under the MIT License.
