# Changelog

## [2.1.1](https://github.com/litalico-engineering/eg-r2/compare/2.1.0...2.1.1) - 2026-12-22

### Other Changes
- chore: bump rector to 2.9.4 to fix phpdoc-parser conflict with PHPStan 2.4 by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/108
- fix: use request field names for validation rule keys by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/105
- fix: align request property hydration and validation labels by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/106

## [2.1.0](https://github.com/litalico-engineering/eg-r2/compare/2.0.0...2.1.0) - 2026-11-29

### Other Changes
- add php8.6 support by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/71

## [2.0.0](https://github.com/litalico-engineering/eg-r2/compare/1.5.3...2.0.0) - 2026-11-16

### Other Changes
- feat: support OpenAPI 3.1 nullable type arrays by @yuichiro-takeda-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/66
- ci: set up PHP before running tagpr by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/68
- ci: stop staging ignored composer.lock in prerelease_for_tagpr by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/69
- chore: bump rector to 2.8.5 to fix php-parser conflict with PHPStan 2.3 by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/70

## [1.5.3](https://github.com/litalico-engineering/eg-r2/compare/1.5.2...1.5.3) - 2026-10-13

### Other Changes
- :bug: Recognize attribute classes that inherit from Property during reflection by @yuichiro-takeda-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/64

## [1.5.2](https://github.com/litalico-engineering/eg-r2/compare/1.5.1...1.5.2) - 2026-09-13

### Other Changes
- fix: make security fixtures PSR-4 compliant by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/61
- feat: generate response examples from OpenAPI schemas by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/62

## [1.5.1](https://github.com/litalico-engineering/eg-r2/compare/1.5.0...1.5.1) - 2026-07-13

### Other Changes
- Fix route name generation for route cache compatibility by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/59

## [1.5.0](https://github.com/litalico-engineering/eg-r2/compare/1.4.4...1.5.0) - 2026-07-10

### Other Changes
- Drop Laravel 11 support and migrate compatibility baseline by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/56
- feat: generate unique route names from operationId by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/54

## [1.4.4](https://github.com/litalico-engineering/eg-r2/compare/1.4.3...1.4.4) - 2026-05-11
### Other Changes
- Add OpenAPI security middleware mapping by @k2tzumi in https://github.com/litalico-engineering/eg-r2/pull/51

## [1.4.3](https://github.com/litalico-engineering/eg-r2/compare/1.4.2...1.4.3) - 2026-04-13
### Other Changes
- laravel13 by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/48

## [1.4.2](https://github.com/litalico-engineering/eg-r2/compare/1.4.1...1.4.2) - 2026-03-11
### Other Changes
- Add Trait for Auto-generating FormRequest attributes() Method from OpenAPI Property Attributes by @k2tzumi in https://github.com/litalico-engineering/eg-r2/pull/45

## [1.4.1](https://github.com/litalico-engineering/eg-r2/compare/1.4.0...1.4.1) - 2026-03-10
### Other Changes
- Add test for nullable enum parameter validation by @k2tzumi in https://github.com/litalico-engineering/eg-r2/pull/41
- add php8.5 support by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/46

## [1.4.0](https://github.com/litalico-engineering/eg-r2/compare/1.3.1...1.4.0) - 2026-02-06
### New Features 🎉
- default value by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/33
### Other Changes
- Add export-ignore for rector.php and Makefile by @sasezaki in https://github.com/litalico-engineering/eg-r2/pull/37
- Bump up version by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/40

## [1.3.1](https://github.com/litalico-engineering/eg-r2/compare/1.3.0...1.3.1) - 2025-05-01
### Other Changes
- fix: check Generator::UNDEFINED or not by @kazuki-tamahori-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/35

## [1.3.0](https://github.com/litalico-engineering/eg-r2/compare/1.2.0...1.3.0) - 2025-04-24
### Other Changes
- Update libs by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/31

## [1.2.0](https://github.com/litalico-engineering/eg-r2/compare/1.1.0...1.2.0) - 2025-03-31
### Other Changes
- Laravel 12.x Compatibility by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/29

## [1.1.0](https://github.com/litalico-engineering/eg-r2/compare/1.0.1...1.1.0) - 2025-03-31
### Other Changes
- PHP8.4, Lint,CI settings by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/27

## [1.0.1](https://github.com/litalico-engineering/eg-r2/compare/1.0.0...1.0.1) - 2025-01-06
### Other Changes
- Fix no license information by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/24
- :construction_worker: add php8.4 by @tyamahori in https://github.com/litalico-engineering/eg-r2/pull/26
- Add condition to apply all cs fixer and rector by @kai-nagao-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/23

## [1.0.0](https://github.com/litalico-engineering/eg-r2/compare/0.0.6...1.0.0) - 2024-07-31
### Other Changes
- for laravel11 and PHPUnit11 by @kazuki-tamahori-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/9

## [0.0.6](https://github.com/litalico-engineering/eg-r2/compare/0.0.5...0.0.6) - 2024-07-31
### Other Changes
- Support for nested objects by @k2tzumi in https://github.com/litalico-engineering/eg-r2/pull/19

## [0.0.5](https://github.com/litalico-engineering/eg-r2/compare/0.0.4...0.0.5) - 2024-07-29
### Other Changes
- Add Support for Directly Specifying Laravel-Supported Validation Options by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/18

## [0.0.4](https://github.com/litalico-engineering/eg-r2/compare/0.0.3...0.0.4) - 2024-07-17
### Other Changes
- Refactoring to handle multiple exception messages as JSON strings by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/14

## [0.0.3](https://github.com/litalico-engineering/eg-r2/compare/0.0.2...0.0.3) - 2024-07-16
### Other Changes
- Fixing `Could not parse payload repository URL` by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/12

## [0.0.2](https://github.com/litalico-engineering/eg-r2/compare/0.0.1...0.0.2) - 2024-07-16
### Other Changes
- Fix Release workflow by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/4
- Fix readme by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/6
- Notify packagist of package updates upon release. by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/11

## [0.0.1](https://github.com/litalico-engineering/eg-r2/commits/0.0.1) - 2024-02-05
### Other Changes
- First commit by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/1
- Update CREDITS file when creating PR for release with tagpr by @katsumi-kato-LITALICO in https://github.com/litalico-engineering/eg-r2/pull/3
