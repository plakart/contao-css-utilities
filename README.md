# plakart/contao-css-utilities

CSS classes for editors in Contao 5.7+ and 6, without CSS knowledge:

- **Spacing utilities:** Tailwind-style margins and paddings (`mt-4`, `pb-2` …) via
  four select fields on content elements, articles and form fields. The bundle
  ships the CSS.
- **CSS class selection:** groups of named CSS classes (e.g. "Button style",
  "Article width") that you maintain in the back end. Editors pick them via select
  fields on content elements, articles, form fields, modules, pages, news and
  events. Your theme provides the CSS.

## Installation

```console
composer require plakart/contao-css-utilities
```

Then run the Contao migrations (`contao:migrate` or the Contao Manager) to add the
database tables and columns.

The utility fields and the class selection field (`pcuClasses`) are `exclude`d by
default — grant them to non-admin user groups in the back-end permissions. The
module "Layout → CSS classes" needs the module permission as well.

## Spacing utilities

- 52 fixed classes: `mt-0…12`, `mb-0…12`, `pt-0…12`, `pb-0…12`
- Values are fluid (`clamp()`) and defined as CSS custom properties
  `--pcu-space-1…--pcu-space-12`, so a theme can override the scale without renaming classes
- `utilities.css` is loaded automatically on every page (classic and modern Twig
  layouts); each page layout has a "Disable utility CSS" checkbox to opt out

Override the scale in your theme after `utilities.css` is loaded:

```css
:root {
    --pcu-space-4: 1.25rem;
}
```

### Additional spacing steps

The steps 0–12 are fixed and ship with CSS. Override their values in your theme via
the `--pcu-space-*` variables.

For more steps, open **Layout → CSS classes → Additional spacing** and add whole
numbers from 13. They appear in all four spacing selects right away. **The bundle
does not ship CSS for them** — the edit view shows a snippet to copy into your theme
(e.g. `spacings.css`):

```css
html:root {
  --pcu-space-13: 20rem;
}

.mt-13 { margin-top: var(--pcu-space-13) !important; }
.mb-13 { margin-bottom: var(--pcu-space-13) !important; }
.pt-13 { padding-top: var(--pcu-space-13) !important; }
.pb-13 { padding-bottom: var(--pcu-space-13) !important; }
```

Classes of the form `mt-<number>`, `mb-<number>`, `pt-<number>` and `pb-<number>` are
managed by the bundle: on save they are replaced by the current selection, even for
deleted steps. A record that still uses a deleted step shows it as "unknown option"
until another value is chosen.

## CSS class selection

### Groups and classes

In **Layout → CSS classes** you create groups, and classes within each group.

| Group setting | Meaning |
|---|---|
| Title | Label of the select field editors see |
| Alias | Stable key (`a-z`, `0-9`, `-`, `_`), generated from the title. Unique per theme: groups of different themes may share an alias. Selections are stored under it — **changing it drops the selection of existing records on their next save** |
| Multiple choice | Multiple select instead of a single select |
| Show in | Content elements, articles, form fields, modules, pages, news, events (news and events only if the bundle is installed) |
| Types | For content elements, modules and form fields: limit to certain types, e.g. only "Hyperlink". Empty = all types |
| Themes | Only offer the group for records of these themes (see below). Empty = all themes |
| Published | Only published groups and classes are offered |

A class can consist of several classes separated by spaces (`btn btn-primary`).
Groups appear in alphabetical order, classes in the order of the list.

In the edit form the spacing fields and the class selects share the legend "CSS
classes". The class selects are searchable by label and by CSS class name.

### How classes reach the front end

On save, the selected classes are written into the record's CSS class field
(`cssID` for content elements, articles and modules; `class` for form fields;
`cssClass` for pages, news and events), together with the spacing utilities.
Classes typed in by hand are kept.

Records keep their classes until they are saved again. That means:

- If you rename or delete a class in the module, existing records keep the old class
  until they are re-saved.
- If a record's type changes (e.g. text → hyperlink), selections of groups that no
  longer apply are removed on save.

### Several websites (themes)

One installation can host several websites, each with its own theme. Restrict a group
to one or more themes with the field "Themes"; editors then only see it on records of
those themes. Groups without themes are offered everywhere, so installations with a
single website need no change.

The theme of a record is resolved like this:

| Record | Theme |
|---|---|
| Page | its page layout (inherited from the parent pages, like Contao does) → theme |
| Article | its page |
| Content element | its article's page; nested elements walk up to their parent; in news and events the reader page ("Redirect page") of the archive or calendar |
| News, event | the reader page of the archive or calendar |
| Module | the theme it belongs to |
| Form field | — (forms can be embedded anywhere) |

If no theme can be resolved (form fields, pages without layout, archives without reader
page), the installation's only theme is used if there is exactly one; otherwise only
groups without theme restriction are offered. Use unrestricted groups for form fields
in multi-site installations.

Two groups may share an alias as long as no theme sees both (e.g. `buttons` for theme A
and `buttons` for theme B; not `buttons` for all themes plus `buttons` for theme A).
Selections are stored by alias and resolved against the record's theme.

Selections of groups that are hidden on a record only because of their theme (e.g. the
record moved to another site, or its theme cannot be resolved temporarily) are kept on
save, including their classes in the front end.

### Preset file, import and export

Groups and classes can be exchanged as JSON — see [docs/preset-format.md](docs/preset-format.md).

- **Export:** "Export" in the module; optionally filter by theme, choose groups and
  classes, download a JSON file. A file can contain each alias only once, so export
  one theme at a time if themes share aliases.
- **Import:** "Import" in the module; upload a JSON file or load a configured preset
  file, optionally choose the theme to import into, then choose in a preview what to
  import. Groups are matched by alias, classes by their CSS class within the group,
  so nothing is duplicated.
  - Into a theme: groups are matched among the groups of that theme and the groups
    without theme restriction; new groups are restricted to the theme.
  - Without a theme: groups are matched among the groups without theme restriction.
    An alias that is only used by theme groups cannot be imported this way (shown as
    a conflict) — import into a theme instead.
  - New groups and classes are preselected.
  - Existing ones stay unchanged by default. If they differ from the file (title,
    multiple choice, "show in" and types, published; for classes: label, published),
    the preview lists the differences and you can check "update" per group or class.
  - Alias, CSS class and themes are never changed by an import: a renamed alias or
    class in the file shows up as a new group or class.
- **On install:** if the project contains the preset file and no group exists yet,
  `contao:migrate` imports it once. If you later delete all groups and the file still
  exists, the next migration imports it again. An invalid file is skipped by the
  migration; the import in the back end shows the error.

The preset file defaults to `files/theme/css-classes.json`. Change it in
`config/config.yaml`:

```yaml
plakart_css_utilities:
    preset_file: 'files/my-theme/css-classes.json' # relative to the project directory
```

For several websites, bind one preset file per theme. The theme is matched by its name
(`tl_theme.name`; use unique names):

```yaml
plakart_css_utilities:
    preset_files:
        - { file: 'files/theme-site-a/css-classes.json', theme: 'Site A' }
        - { file: 'files/theme-site-b/css-classes.json', theme: 'Site B' }
```

- `contao:migrate` imports each file into its theme once the theme exists, so themes
  created later (e.g. by a seeder) are picked up by the next migration. Each file is
  imported into its theme only once, even if nothing was new; imports are recorded in
  `tl_pcu_preset_import` (delete the row to import again). A recreated theme (new ID)
  is imported again.
- With `preset_files` configured, the default unscoped `preset_file` is not used unless
  you set `preset_file` explicitly; an explicit unscoped file is imported first, as
  before only while no groups exist.
- The preset format has no theme information: the same file can be imported into
  several themes.

## Development

```console
composer test          # PHPUnit (needs pdo_sqlite)
composer phpstan       # static analysis
composer cs-fix        # code style
composer generate-css  # regenerate public/css/utilities.css (never edit by hand)
```
