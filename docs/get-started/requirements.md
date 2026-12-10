# Requirements

## System Requirements

| Requirement | Version |
|-------------|---------|
| [Craft CMS](https://craftcms.com/) | 5.12.5+ |
| [PHP](https://php.net/) | 8.2+ |

## Dependencies

Composer pulls these packages automatically. Craft plugin dependencies also need to be installed in the Control Panel.

| Package | Version | Purpose |
|---------|---------|---------|
| [lindemannrock/craft-plugin-base](https://github.com/LindemannRock/craft-plugin-base) | 5.41.0+ | Shared base plugin utilities (helpers, traits, layouts) |
| [lindemannrock/craft-logging-library](https://github.com/LindemannRock/craft-logging-library) | 5.21.1+ | Required by Composer. Install in the control panel to view logs. |
| [openspout/openspout](https://github.com/openspout/openspout) | 4.28.5+ | Memory-bounded XLSX generation; downloaded automatically by Composer |

## Optional Integrations

| Package | Version | Purpose |
|---------|---------|---------|
| [verbb/formie](https://verbb.io/craft-plugins/formie) | 3.0+ | Enables the Formie form-submissions data source |

The Formie data source only appears when Formie is installed and enabled. The built-in Craft Entries and Craft Categories data sources work on every Craft install without any optional packages.

## Upgrading an existing installation

Pause queue workers and let active jobs finish. Deploy the updated package, run `php craft up`, then resume workers. The migration from schema 1.0.0 adds an empty scheduling checkpoint to existing reports. Replay protection starts with the first occurrence saved by the updated scheduler. If a scheduled run was already interrupted before the upgrade, check its export history before running it again.
