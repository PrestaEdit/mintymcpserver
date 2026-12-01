# PrestaShop 1.7.8 build (spike)

The module is written for PHP 8.1 and PrestaShop 8.1+ / 9. PrestaShop 1.7.8 runs on PHP 7.1 to 7.4,
Symfony 3.4 and Twig 1, so it cannot load that code. This directory builds a separate PHP 7.4 variant
from the same sources, so there is still one code base to maintain.

```bash
RECTOR=/path/to/vendor/bin/rector build/prestashop-1.7.8/build.sh /tmp/mintymcpserver-178
```

1. `convert.py` rewrites what Rector cannot downgrade, or what differs in the 1.7.8 core:
   - the 4 enums (`Capability`, `ChangeOperation`, `DenialReason`, `TestMailResult`) become classes
     with one shared instance per case (`Capability::PRODUCTS_READ` -> `Capability::PRODUCTS_READ()`),
     keeping `->value`, `->name`, `cases()`, `from()`, `tryFrom()`, `===` and `json_encode()`;
   - class constants that use an enum case become static methods;
   - two `?? throw` expressions;
   - `config/admin/services.yml`: explicit `class:` keys (without them Symfony 3.4 breaks the whole
     back office, not only the module pages);
   - `ProductAttribute` is still named `Attribute`; `array_is_list()` polyfill; no `GdImage` types;
   - order commands: Symfony 3.4 translator interface, `OrderProductRemover` constructor,
     `AddPaymentCommand` without employee, `Order::getWsShippingNumber()`.
2. Rector (`DowngradeLevelSetList::DOWN_TO_PHP_74`) downgrades the syntax (readonly, promoted
   properties, match, union types, mixed, nullsafe, named arguments...): about 240 files.
3. `ps_versions_compliancy` min `1.7.8.0`, autoloader dumped for PHP 7.4 without the platform check.

## CI

The `prestashop-178` job of `.github/workflows/ci.yml` runs on every push and pull request:
`build.sh`, then `ci/smoke.sh`, which on a throwaway PrestaShop 1.7.8.11 / PHP 7.4 shop (Flashlight
image + MariaDB, in Docker):

- checks that every PHP file of the build parses on PHP 7.4;
- installs the module, then checks that the back office still boots (a services.yml that Symfony 3.4
  rejects takes the whole back office down);
- issues an access key (`ci/issue-token.php`) and runs `ci/smoke.py`: the 170 tools are listed, every
  read tool is called with generated arguments, then the writes that depend on the 1.7.8 core
  (order creation, line add, payment, discount, tracking number, cancel products, refund preview,
  feature and attribute values). Any unexpected error fails the job.

The zip of the build is attached to the run as the `mintymcpserver-ps178` artifact.

Locally, with Docker and Rector:

```bash
RECTOR=/path/to/vendor/bin/rector build/prestashop-1.7.8/build.sh /tmp/mintymcpserver-178
build/prestashop-1.7.8/ci/smoke.sh /tmp/mintymcpserver-178
```

## What was checked (PrestaShop 1.7.8.11, PHP 7.4.33, Flashlight image)

- every PHP file of the build parses on PHP 7.4;
- install, the 7 back-office screens, settings (profiles), translation guidelines, photo upload;
- MCP endpoint: 170 tools, every read tool (79) and write tool (91) called with generated
  arguments: no failure specific to 1.7.8 left;
- every order tool that builds core command handlers (carrier, addresses, payment, discounts,
  invoice, line add/update/delete, partial/standard refunds, returns, cancel products);
- photo attach with thumbnails; full OAuth flow (registration, login, consent, PKCE token,
  refresh, revocation).

Not checked: PHP 7.1-7.3 (the target is 7.4), multistore, PrettyBlocks, undo from the history screen,
PHPStan against the 1.7.8 core.

## Limits

- `convert.py` works on source patterns (regular expressions with assertions): a change of form
  upstream can break the build; the CI job above is there to catch it.
- The smoke test does not cover the back-office screens beyond the boot check (they were checked by
  hand), nor OAuth.
- PHP 7.4 and PrestaShop 1.7.8 no longer get security fixes.
