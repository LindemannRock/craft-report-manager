# Requirements

## System Requirements

| Requirement | Version |
|-------------|---------|
| [Craft CMS](https://craftcms.com/) | 5.12.7+ |
| [PHP](https://php.net/) | 8.2+ |

## Dependencies

Composer pulls these packages automatically. Craft plugin dependencies also need to be installed in the Control Panel.

| Package | Version | Purpose |
|---------|---------|---------|
| [lindemannrock/craft-plugin-base](https://github.com/LindemannRock/craft-plugin-base) | Build with `StreamingXlsxWriter` | Shared utilities and standard Excel exports |
| [lindemannrock/craft-logging-library](https://github.com/LindemannRock/craft-logging-library) | 5.21.3+ | Optional — install in CP for log viewing |

Before upgrading, verify that the Base package installed on the web server and every queue worker includes `lindemannrock\base\export\StreamingXlsxWriter`. The Composer constraint alone does not guarantee that the class is available.

## Optional Integrations

| Package | Version | Purpose |
|---------|---------|---------|
| [verbb/formie](https://verbb.io/craft-plugins/formie) | 3.x or 4.6.1+ within 4.x | Enables the Formie form-submissions data source |

On PHP 8.2, Formie 4.6.1 can prevent Composer from resolving dependencies because it requires OpenSpout. Formie 4.6.2 removes that requirement.

The Formie data source only appears when Formie is installed and enabled. The built-in Craft Entries and Craft Categories data sources work on every Craft install without any optional packages.

## Upgrading an existing installation

Pause new exports and let active jobs finish. Check delayed retries before stopping workers. Deploy the same packages to all web and worker processes, run `php craft up`, then restart workers and resume exports. The migration from schema 1.0.0 adds an empty scheduling checkpoint to existing reports. Replay protection starts with the first occurrence saved by the updated scheduler. If a scheduled run was already interrupted before the upgrade, check its export history before running it again.
