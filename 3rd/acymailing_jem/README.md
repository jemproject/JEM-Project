# JEM - Events for AcyMailing

This add-on replaces the former AcyMailing 5.x Joomla plugin and inserts JEM
events into emails created with AcyMailing 10.

## Compatibility

- Joomla 5.4 or Joomla 6
- JEM 5.0.1
- AcyMailing 10 (verified against 10.11.1)
- PHP 8.3 or newer

## Installation

Install `acym_jem.zip` from **System > Install > Extensions** in the Joomla
administrator. The package is a Joomla file extension and installs the AcyMailing
add-on at:

`administrator/components/com_acym/dynamics/jem/plugin.php`

Alternatively, extract the archive and copy its `jem` directory manually into
`administrator/components/com_acym/dynamics`.

Remove or uninstall the old `AcyMailing - JEM` / `tagjem` Joomla plugin first.
Its AcyMailing 5.x events are not used by this version.

After installation, **JEM - Events for AcyMailing** is registered in **AcyMailing > Add-ons > My
add-ons**. Open the AcyMailing email editor to use it in the dynamic-content
integrations when JEM is installed and enabled.

The separate `acym_jem_acyba.zip` archive contains only the `jem` add-on folder.
It is the distribution format to submit to Acyba for review and possible
publication in **Available add-ons**; it is not the Joomla installer.

The editable source of the catalog banner is stored in `assets/banner.svg`.

## Features

- Insert published events one by one.
- Search and filter the event picker by JEM category.
- Insert upcoming events automatically by category and date range.
- Insert the next upcoming event with a dedicated dynamic preset.
- Include or exclude events without a date.
- Restrict automatic content to featured events.
- Display the title, date, venue, description, image, and read-more link.
- Control whether the integration is available from the frontend email editor.
- Select a published JEM menu item when building event links.
- Preview the generated event URL before Joomla applies SEF routing.
- Exclude events and categories that are not available to public email readers.
- Respect the selected email language when resolving dynamic events.
- Support automatic campaigns, the "only new" option, and custom layouts.

## Translations

The add-on's own labels and installer messages use `PLG_ACYM_JEM_...` keys.
Only English is bundled, in `jem/language/en-GB/plg_acym_jem.ini`.
Copy the entire `jem` directory, including its English `language` directory,
when installing manually or preparing the AcyMailing catalog archive.

Other translations are distributed in separate JEM language packs. Their
`plg_acym_jem.ini` file must be installed at
`administrator/language/<language-tag>/plg_acym_jem.ini`. This shared file is
loaded for both frontend and backend email editors, using the current user's
interface language. Missing translations fall back to English.

To customise text without losing it on an update, use Joomla **System >
Manage > Language Overrides**, select the language and Administrator client,
and enter the `PLG_ACYM_JEM_...` constant manually if it is not listed.
For the frontend email editor, create the equivalent Site override.

For example, `PLG_ACYM_JEM_FROM_DATE` and `PLG_ACYM_JEM_TO_DATE` label the
date interval (German: Von / Bis). Shared `ACYM_...` labels and the date picker
belong to AcyMailing. The add-on does not change its date format or parser.
To contribute another language, translate the English INI, keeping constants
and placeholders unchanged, and include it in the separate language pack.
