# Translations

Report Manager includes full translations for 12 languages out of the box.

## Supported Languages

| Language | Code |
|----------|------|
| English | `en` |
| German | `de` |
| French | `fr` |
| Dutch | `nl` |
| Spanish | `es` |
| Arabic | `ar` |
| Italian | `it` |
| Portuguese | `pt` |
| Japanese | `ja` |
| Swedish | `sv` |
| Danish | `da` |
| Norwegian Bokmål | `nb` (also `no`) |

Translations are automatically applied based on the user's preferred language in Craft's Control Panel settings.

Choose **Norwegian Bokmål** in your Craft account. For custom wording in the control panel, use `translations/nb/report-manager.php`. Sites using `nb-NO` also fall back to `nb`. Existing `no` and `no-NO` sites keep their `no` overrides. Nynorsk (`nn`) is a separate language.

## Overriding Translations

You can override any translation string by creating a static translation file in your project:

```
translations/
└── de/
    └── report-manager.php
```

```php
<?php

return [
    'Reports' => 'Berichte',  // Override the default
];
```

Only the keys you include in your override file will be replaced — all other strings will use the plugin's built-in translations.

See [Craft's Static Translation Strings](https://craftcms.com/docs/5.x/system/sites.html#static-message-translations) for more details.

### Using Translation Manager

If you have [Translation Manager](https://github.com/LindemannRock/craft-translation-manager) installed, you can override translations directly from the Control Panel:

1. Add a new translation category using the plugin handle (`report-manager`)
2. Edit translations through the Translation Manager interface

Available languages are based on the site languages active in your Craft installation.

## Contributing Translations

If you find a translation error or want to improve a translation, please [open an issue](https://github.com/LindemannRock/craft-report-manager/issues) with:

- The language affected
- The current (incorrect) string
- Your suggested correction
