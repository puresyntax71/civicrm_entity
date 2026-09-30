# Running the CiviCRM Entity test suite

## Unit tests

No database, no CiviCRM bootstrap:

```bash
cd /path/to/drupal/web
../vendor/bin/phpunit -c core modules/contrib/civicrm_entity/tests/src/Unit
```

Some unit tests touch CiviCRM's `CRM_*` classes, which Composer does not
autoload. They register CiviCRM's own class loader through
`Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait`. That only
makes classes loadable; it does not connect to a database.

Note that PHPUnit evaluates data providers **before** `setUpBeforeClass()`, so
a provider referencing `CRM_Utils_Type` constants has to register the loader
itself. `Api4MetadataNormalizerTest::dataTypeProvider()` shows the pattern.

Two limits are worth knowing before adding unit tests:

- **Static BAO calls cannot be mocked.** Ten of the write adapters under
  `src/Api/Write` call static CiviCRM BAOs, so only their non-BAO branches
  are unit testable. The rest live in the kernel suite.
- **CiviCRM sometimes aborts rather than throwing.** `CoreUtil::getInfoItem()`
  reaches a bare `die()` when no DSN is configured, which no `try`/`catch` can
  contain. Anything downstream of it must be a kernel test.

## Kernel tests

The kernel suite **installs a complete CiviCRM** into whatever database
`SIMPLETEST_DB` points at, and asserts up front that no `civicrm_` tables are
already present.

> **Point `SIMPLETEST_DB` at a scratch database, never at a real site
> database.** Aiming it at a working CiviCRM site's database will fail the
> pre-flight assertion at best.

Create a dedicated empty database once:

```sql
CREATE DATABASE civicrm_entity_kerneltest CHARACTER SET utf8mb4;
```

Then run with it, reusing your site's credentials:

```bash
cd /path/to/drupal/web
export SIMPLETEST_DB="mysql://USER:PASSWORD@localhost:3306/civicrm_entity_kerneltest"
export SIMPLETEST_BASE_URL="http://localhost"
export BROWSERTEST_OUTPUT_DIRECTORY="/tmp/civicrm-entity-test-output"
export SYMFONY_DEPRECATIONS_HELPER=disabled
mkdir -p "$BROWSERTEST_OUTPUT_DIRECTORY"

../vendor/bin/phpunit -c core modules/contrib/civicrm_entity/tests/src/Kernel
```

Every test installs CiviCRM from scratch and runs in its own process, so the
suite takes roughly 40 seconds per test. When iterating, run a single file:

```bash
../vendor/bin/phpunit -c core \
  modules/contrib/civicrm_entity/tests/src/Kernel/Api/CustomFieldTest.php
```

### When a run leaves the database dirty

Each test drops its CiviCRM tables on teardown, but a test that errors hard can
skip that, and the next run then refuses to start:

```
RuntimeException: The provided database connection in SIMPLETEST_DB contains
CiviCRM tables, use a different database.
```

The database is not broken; it just has leftovers. Drop everything in the
scratch database and run again:

```sql
DROP DATABASE civicrm_entity_kerneltest;
CREATE DATABASE civicrm_entity_kerneltest CHARACTER SET utf8mb4;
```

This is worth knowing because the failure appears on whichever test happens to
run first, which makes it look like that test is broken when it is not.

### Mocked versus real CiviCRM

`CivicrmEntityTestBase` replaces `civicrm_entity.api` with a Prophecy double by
default, which keeps the older tests fast and independent of CiviCRM data.
Tests that need to exercise the real gateway, clients, capability registry and
validator opt out:

```php
protected bool $mockCivicrmApi = FALSE;
```

Everything under `tests/src/Kernel/Api/` uses the real stack.

### Permissions

CiviCRM Entity does not enforce CiviCRM permissions by default, because API3
never did and the module has always gated access through Drupal instead.
Tests that assert routing or field mapping should pin the setting so results
do not depend on whether the test user has a linked CiviCRM contact:

```php
$this->config('civicrm_entity.settings')
  ->set('check_permissions', FALSE)
  ->save();
```

## The backend mode a test runs in

Every test that does not name a mode runs in `api3`, and the base classes now
say so explicitly rather than leaving it to be inherited:
`Kernel\CivicrmEntityTestBase`, `Kernel\Handler\KernelHandlerTestBase` and
`FunctionalJavascript\CivicrmEntityTestBase` each pin `api_backend` in
`setUp()`. Subclasses set their own mode afterwards and take precedence.

The two suites differ in why the pin is there. A kernel test never installs a
module's `config/install`, so `api_backend` was simply absent and the registry
resolved `MODE_FALLBACK` (`api3`); those pins change no behaviour and exist so
the mode is chosen rather than emergent. A browser test does install the
module for real, so `config/install` applies -- and since it now ships
`api4_native`, that suite would otherwise have moved to API4 field names
without a single assertion being rewritten.

Coverage of the shipped default is therefore separate, in
`Unit\Api\CiviEntityCapabilityRegistryTest::testShippedInstallConfigurationIsApi4Native()`,
which reads the YAML directly.

## Compatibility gates

Two gates guard the compatibility schema and its fallback shape:

- `Kernel/Api/BaseFieldParityTest::testMatchesCheckedInBaseline()` compares
  derived base fields with the checked-in baseline. This detects schema drift;
  `api3` and `auto` share live API3 metadata, so comparing those modes cannot.
- `Kernel/Api/ManifestCoverageTest` verifies that the fallback shape covers live
  API3 fields and does not retain fields CiviCRM dropped. Missing fields would
  disappear when their component is disabled; obsolete fields would become
  phantom base fields on the fallback path.

`Unit/Api/CiviEntitySchemaManifestTest` also verifies that all 53 entities retain
all frozen fallback fields and their types, plus the Activity alias map.

`api4_native` presents API4's own field names and types when live metadata is
available. Its behaviour is pinned separately by
`Kernel/Api/Api4NativeFieldNamesTest.php`, and it is included in the mode loops
of `CustomFieldTest`, because custom fields must retain their `custom_N` names.
All three modes use the manifest when live metadata cannot answer.

See `docs/api4-native-mode.md`.

Against a running site the same ground is covered by:

```bash
../vendor/bin/drush civicrm-entity:api-audit --format=json
```

which reports, per entity, the selected backend, fields missing from API4,
fields missing from the manifest, and configuration drift.

## Regenerating the manifest

`CiviEntitySchemaManifest::FIELDS` is generated, never hand-edited:

```bash
../vendor/bin/drush civicrm-entity:generate-manifest --output=/tmp/fields.php
```

Run the generator when `ManifestCoverageTest` fails after a CiviCRM schema
change. Review the diff, splice the result into the class, bump `VERSION`, and
re-run the gates. The manifest preserves a fallback shape for entities whose
component or extension is disabled and those with no available metadata. It
must track live fields so disabling a component does not change its base
fields. It also retains the API3-era names and Activity aliases used by the
audit and field mapper.

## Static analysis

```bash
cd modules/contrib/civicrm_entity
../../../../vendor/bin/phpcs -q --standard=Drupal,DrupalPractice src tests/src/Unit
../../../../vendor/bin/phpstan analyse -c phpstan.neon.dist --no-progress \
  --autoload-file=../../../autoload.php
```

`phpstan.neon.dist` points PHPStan at the CiviCRM source through
`scanDirectories`. Without it every Civi call is reported as `class.notFound`
and the analysis is meaningless.
