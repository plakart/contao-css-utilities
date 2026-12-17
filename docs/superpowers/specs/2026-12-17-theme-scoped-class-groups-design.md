# Design: theme-scoped class groups (version 2.1)

Date: 2026-12-17
Status: implemented (2.1)

## Purpose

One Contao installation often hosts several websites: several root pages, each with
its own page layouts in its own theme. Until 2.0 every class group was offered on
every record, so editors of site A saw the button styles of site B, and two sites
built from the same theme template (`plakart/contao-barebone`) could not both import
their `css-classes.json`: the group aliases (`buttons`, `article-width` …) were
globally unique.

Version 2.1 lets admins restrict a class group to one or more themes. The record
being edited is resolved to its theme and only the groups of that theme (plus
unrestricted groups) are offered. The same alias may exist once per theme. Preset
files can be bound to a theme.

Installations without theme restrictions behave exactly as before.

## Decisions

| Topic | Decision |
|---|---|
| Restriction | New field `themes` on `tl_pcu_class_group` (checkbox list, `foreignKey` `tl_theme.name`, serialized IDs). Empty = all themes |
| Visible groups | A group is visible for theme `T` if `themes` is empty or contains `T`; for an unknown theme (`null`) only if `themes` is empty |
| Theme of a record | `ThemeResolver` walks the record up to a page, the page's layout (inherited like `PageModel::loadDetails()`), the layout's `pid` (= theme). Modules carry the theme directly (`tl_module.pid`) |
| Fallback (no theme) | If no theme can be resolved and the installation has **exactly one theme**, that theme is used; otherwise only unrestricted groups are offered |
| Alias uniqueness | Per scope: two groups with the same alias must not overlap, i.e. not both be visible for any theme. Unrestricted overlaps everything. DB key `alias` changes from `unique` to `index`; validated in save callbacks |
| Hidden groups on save | Stored selections of groups that apply to the record's target/type but are hidden only because of their theme restriction are **kept** (in `pcuClasses` and in the class column). Groups that no longer apply by target/type, or no longer exist, are dropped as before |
| Preset format | Unchanged, `version: 1`. No `themes` in the file: theme IDs are installation-specific and the same template file is shared by several sites. The theme is chosen at import time |
| Preset files | New `preset_files` list of `{file, theme}`; `theme` is matched by `tl_theme.name` (lowest ID wins if names repeat). `preset_file` stays the unscoped file |
| Migration | Unscoped file: unchanged (only while groups and spacing steps are empty). Scoped file: once its theme exists and it has not been imported for that theme yet; tracked in `tl_pcu_preset_import` (theme ID + configured path) |
| Back-end import | Optional target theme ("Import into theme"). Groups are matched by alias among the groups visible in the target theme. New groups get `themes = [target]` |
| Back-end export | Optional theme filter (groups visible in that theme). An export with two groups of the same alias is refused (the file would be invalid) |

## Theme resolution

`ClassSelection\ThemeResolver` (DBAL, memoized per request, `ResetInterface`):

| Table | Path |
|---|---|
| `tl_page` | the page itself |
| `tl_article` | `pid` → page |
| `tl_content` | `ptable` `tl_article` (or empty, legacy) → article → page; `tl_content` → parent element, recursively (max. 32 levels); `tl_news` → news → archive `jumpTo`; `tl_calendar_events` → event → calendar `jumpTo`; any other `ptable` → unknown |
| `tl_module` | `pid` is the theme |
| `tl_news` | archive `jumpTo` → page |
| `tl_calendar_events` | calendar `jumpTo` → page |
| `tl_form_field` | unknown (a form can be embedded on any site) |

Page layout: own `layout` if `includeLayout` is set; otherwise the first parent (up to
and including the root page) with `includeLayout` provides `subpageLayout ?: layout`.
This is the logic of `PageModel::loadDetails()`, which is identical in Contao 5.7 and
6.0 (`tl_page.layout`, `subpageLayout`, `includeLayout`; `tl_layout.pid` is the theme
for classic and modern/Twig layouts alike). The resolver re-implements it with DBAL
instead of calling `loadDetails()`: no model-registry side effects in DCA callbacks,
no framework boot needed, and it is unit-testable with SQLite.

The resolver is a public, non-final service; projects with other parent tables or
other site concepts can decorate `ThemeResolver::findTheme()`.

### Why this fallback

- Showing **all** groups when the theme is unknown would leak other sites' groups and,
  worse, offer two groups with the same alias on one record (the selection is keyed
  by alias).
- "Only unrestricted groups" alone would hide everything on single-theme
  installations where an admin restricted groups to the only theme (or imported a
  scoped preset file), so the single-theme case uses that theme.
- Form fields in multi-site installs therefore only get unrestricted groups: create
  form field groups without a theme restriction (they rarely differ per site).

## Alias uniqueness

`ClassGroupListener` validates in `fields.alias.save` (and in `fields.themes.save` when
the alias is not part of the same submit, e.g. "edit multiple"). The themes value of
the current submit is taken from the request when the field was submitted, otherwise
from the record, so renaming the alias and changing the themes in one submit works
regardless of field order. Alias generation from the title uses the same scope check.

A database unique key cannot express "unique per overlapping theme set", so the
`unique` key is replaced by a plain index (schema update via `contao:migrate`).

## Selection storage

`pcuClasses` stays `alias => classes`. Because at most one group per alias is visible
for a theme, the alias resolves unambiguously against the record's theme.

`ClassAttributeListener` (onsubmit) and `ClassSelectionWidget::validator()` normalize
against the visible groups and then add back the stored entries of hidden groups
(`SelectionNormalizer::preserve()`), filtered to classes those hidden groups define.
Rationale: a record whose theme cannot be resolved temporarily (archive without
`jumpTo`, page layout changed, article moved) must not lose its front-end classes
just because an editor saved it. The trade-off: classes of a hidden group stay in the
class column until the group becomes visible again and is changed there.

## Preset files

```yaml
plakart_css_utilities:
    preset_files:
        - { file: 'files/theme-site-a/css-classes.json', theme: 'Site A' }
        - { file: 'files/theme-site-b/css-classes.json', theme: 'Site B' }
```

- `preset_file` keeps its meaning (unscoped, default `files/theme/css-classes.json`).
  If `preset_files` is configured and `preset_file` is not, the default unscoped file
  is not used, so a barebone copy at `files/theme/` is not imported unscoped by
  accident. Both can be combined explicitly.
- `PresetFileMigration` handles all sources:
  - unscoped: exactly as before (file valid and non-empty, groups and spacing empty);
  - scoped: file valid and non-empty, theme exists, no row in `tl_pcu_preset_import`
    for (theme ID, configured path). `run()` imports into the theme and writes that
    row even if nothing was new, so `shouldRun()` turns false. Themes created later
    by a seeder are picked up by the next `contao:migrate`.
- Unlike the unscoped file, a scoped file is not re-imported after its groups are
  deleted (delete the `tl_pcu_preset_import` row to force it). A theme recreated with
  a new ID is imported again.

## Import matching

| Import | Existing group used for alias `a` | Otherwise |
|---|---|---|
| Into theme `T` | the group with alias `a` visible in `T` (themes contain `T` preferred, then unrestricted) | new group with `themes = [T]` (never overlaps: no visible group exists) |
| No theme | the unrestricted group with alias `a` | new unrestricted group, unless a theme-restricted group with alias `a` exists: then the group is a **conflict**, shown in the preview and skipped |

Updates never change `themes`. To split a shared (unrestricted) group into per-theme
copies, restrict it to its theme(s) first, then import into the other theme.

## Rejected alternatives

- **`themes` in the preset file (version 2):** IDs are not portable, names differ per
  site, and the barebone template is identical for every site. Binding at import time
  keeps one file for all sites and keeps version 1 as the only format.
- **Binding groups to root pages instead of themes:** themes are where a site's CSS
  lives; several root pages (languages) of one site share a theme.
- **Marker column on `tl_theme`:** would travel with Contao's theme export (`.cto`)
  and suppress the import in another installation.
- **`PageModel::findWithDetails()` for resolution:** see above (side effects, tests).

## Testing

PHPUnit (SQLite): resolver paths (page inheritance, article, content incl. nested,
news/events via `jumpTo`, module, fallback with one/several themes), repository
filtering, preservation of hidden groups, per-theme alias uniqueness, importer per
theme incl. conflicts, exporter duplicate check, migration `shouldRun()` for scoped
files (theme missing → false, run → false, recreated theme → true), backward
compatibility without themes. PHPStan level 6 and tests on Contao 5.7 and 6.0.

## Changes during implementation

- Contao 6 escapes strings returned by `label_callback`s (`RecordLabel::fromCallback()`
  treats them as plain text). The group list label (title, alias, theme names) is
  returned as `RecordLabel::fromHtml()` on Contao 6 and as a string on 5.7.
- The `themes` field sits in the "Visibility" legend before "Show in"; the list panel
  can filter by theme.
- Checked end to end in a Contao 6.0 installation: schema update (`alias` unique key
  → index, `themes` column, `tl_pcu_preset_import`), group list and edit form, import
  preview into a theme (existing unrestricted groups are matched), export theme filter.
