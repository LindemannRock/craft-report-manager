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
| [lindemannrock/craft-logging-library](https://github.com/LindemannRock/craft-logging-library) | 5.21.4+ | Required by Composer; install in Craft to enable log viewing |

Before upgrading, verify that the Base package installed on the web server and every queue worker includes `lindemannrock\base\export\StreamingXlsxWriter`. The Composer constraint alone does not guarantee that the class is available.

## Optional Integrations

| Package | Version | Purpose |
|---------|---------|---------|
| [verbb/formie](https://verbb.io/craft-plugins/formie) | 3.x or 4.7.0+ within 4.x | Enables the Formie form-submissions data source |

The Formie data source only appears when Formie is installed and enabled. The built-in Craft Entries and Craft Categories data sources work on every Craft install without any optional packages.

## Upgrading to Formie 4.7.0

If you previously disabled a field type, preview existing forms before going live. Formie now keeps saved fields of that type on the form, so inputs that were hidden may reappear. Disabling the type prevents editors from adding new fields of that type. Remove any unwanted fields from the form itself. Check the field selection in reports that use those forms.

## Upgrading an existing installation

Pause new exports and let active jobs finish. Check delayed retries before stopping workers. Deploy the same packages to all web and worker processes, run `php craft up`, then restart workers and resume exports. The migration from schema 1.0.0 adds an empty scheduling checkpoint to existing reports. Replay protection starts with the first occurrence saved by the updated scheduler. If a scheduled run was already interrupted before the upgrade, check its export history before running it again.
