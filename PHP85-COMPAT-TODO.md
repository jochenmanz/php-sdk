# PHP 8.5 Compatibility Status

## Branch: `feat/php-version-bump`

## Current State

- PHP 8.5.8 installed, SDK tests run with deprecation warnings
- `composer update` already ran — all dependencies updated to latest versions
- 107 tests, 318 assertions, all pass but with 7 PHP deprecations + 4 library deprecations
- PHPUnit 12.5.31, Guzzle 7.15.1, nette/php-generator 4.2.2

## Remaining Deprecations to Fix

### 1. `ReflectionProperty::setAccessible()` / `ReflectionMethod::setAccessible()` (PHP 8.5)

No-op since PHP 8.1, now deprecated. Remove all calls.

**Files:**
- `tests/DaprTests.php:115` — `$property->setAccessible(true)`
- `tests/ActorStateTest.php:85` — `$method->setAccessible(true)`
- `src/lib/Actors/ActorRuntime.php:235` — `$begin_transaction->setAccessible(true)`

### 2. Dynamic property creation (PHP 8.2+, now error-level in 8.5)

**Source files:**
- `src/lib/Deserialization/Deserializer.php:137` — `$obj->$prop_name = $prop_value` on line 137 assigns a dynamic property when `$reflection->hasProperty($prop_name)` is false. The anonymous class used in `tests/DeserializerTest.php:177` (testSimpleClass) creates a property `$unexpected` that doesn't exist on the class.
- `src/lib/PubSub/Topic.php:54` — `$this->client->extra_headers = [...]` assigns to `TestClient::$extra_headers` which is a dynamic property on `Dapr\Mocks\TestClient` (extends `Dapr\DaprClient`). The old `DaprClient` class declares `public array $extra_headers = []` at line 21, so this is actually fine for the old client — the deprecation triggers because in the test, `TestClient` mock doesn't declare it explicitly but inherits it. Actually `DaprClient` does declare it on line 21. The deprecation is because `extra_headers` is set on the mock object which may not propagate properly. Check if mock respects parent property.

**Test fixture:**
- `tests/Fixtures/TestObj.php` — Only has `public string $foo;`. Test assigns `$obj->bar` and `$obj->a` dynamically. Add `#[AllowDynamicProperties]` attribute or add the properties.

### 3. Nette `Type::VOID` / `Type::MIXED` / `Type::STRING` deprecated constants

**File:** `src/lib/Actors/Generators/FileGenerator.php`
- Line 219: `Type::MIXED` → `Type::Mixed`
- Line 220: `Type::VOID` → `Type::Void`
- Line 239: `Type::VOID` → `Type::Void`
- Line 264: `Type::STRING` → `Type::String`

The class is `Nette\PhpGenerator\Type`. Need to verify the new constant names exist in nette/php-generator 4.2.2.

### 4. `phpunit.xml` — outdated config

Current file uses PHPUnit 9.3 schema and deprecated attributes:
- `convertErrorsToExceptions="true"`
- `convertNoticesToExceptions="true"`
- `convertWarningsToExceptions="true"`

These attributes were removed in PHPUnit 10. Update to PHPUnit 12 schema.

### 5. `JetBrains\PhpStorm\Pure` attribute

Used in several source files. This attribute was deprecated by JetBrains. Consider replacing with `#[\Pure]` (native) or removing entirely. Files:
- `src/lib/DaprClient.php`
- `src/lib/Mocks/TestClient.php`
- `src/lib/Deserialization/Deserializer.php`
- `src/lib/Actors/Generators/FileGenerator.php`

### 6. `composer.json` test script

The test script passes `tests` twice:
```
./vendor/bin/phpunit --testdox tests --coverage-clover coverage.xml tests --coverage-filter src
```
Second `tests` arg is redundant. Also, without xdebug, coverage fails. Consider adding `--no-coverage` fallback.

## Test Before/After Fix

Run with:
```bash
./vendor/bin/phpunit --display-deprecations --display-errors --display-notices tests
```

Target: zero deprecations, zero notices (except PHPUnit internal ones).
