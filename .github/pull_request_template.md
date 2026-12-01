## What and why

<!-- What does this change, and which problem does it solve? Link the issue: Fixes #123 -->

## How to test

<!-- Steps on a PrestaShop 8.1+ or 9 shop: back-office screen, MCP tool call, expected result. -->

## Checklist

- [ ] `composer lint`, `composer test` and `composer phpstan` pass
- [ ] Tests added or updated for the behaviour change
- [ ] New or changed tools are described in `docs/tool-catalog.json`, and `python3 bin/build-tool-catalog.py` was run
- [ ] `composer build-vendor` was run if a class was added, renamed or removed
- [ ] Tested on a multistore shop if the change reads or writes shop-scoped data
