# Fell Register

A directory of Lake District walks, built only with [Loopress](https://loopress.dev) resources: no custom plugin, no code typed in wp-admin. Fourteen real routes in six valleys, the fells they climb, and condition reports filed by volunteer wardens through their own role and REST route. It plays a client site in the Loopress videos, and shows that a Loopress project reproduces a whole data-heavy site on any environment.

## What's inside

| Resource | Where |
|----------|-------|
| Pages (home, find a walk, conditions, fells, about) | `pages/` |
| Page template, trail template, header and footer | `theme/templates/`, `theme/parts/` |
| Theme CSS, the Source Serif 4 fonts, the home page photo | `theme/css/`, `theme/fonts/`, `theme/img/` |
| Global Styles (palette, Fira Sans + Source Serif 4, type scale) | `theme/twentytwentyfive-global-styles.json` |
| Secure Custom Fields, pinned; the child theme kept active | `loopress.json` |
| `trail`, `fell` and `trail_report` post types | `cpt/` |
| `valley`, `difficulty` and `trail_feature` taxonomies | `taxonomies/` |
| Trail facts (a `start` group, a `stages` repeater, a `fells` relationship, conditional fields), fell facts, condition reports | `acf/field-groups/` |
| Trail warden role: files condition reports, nothing else | `roles/trail-warden.json` |
| Administrators and editors get the report capabilities | `hooks/warden-capabilities.php` |
| `GET /trails` (filters, sorting, pages), `GET /trails/<slug>`, `GET` and `POST /reports` | `routes/` |
| `[trail_search]`, `[trail_index]`, `[condition_board]`, `[trail_facts]`, `[fell_list]`, read from the routes above | `hooks/trail-views.php` |
| `[register_info]`: season, wardens, noticeboard, emergency line | `hooks/register-info.php`, `options/fell_register.json` |
| Site title, tagline, pretty permalinks | `options/` |

Loopress ships configuration and code, not content. The walks themselves (valleys, grades, fells, trails, wardens and their reports, photos) live in `content/` and are seeded once per site with `content/seed.py`.

## Deploy it on a site

On a Twenty Twenty-Five site with Loopress Full:

```bash
lps plugin push          # Secure Custom Fields first, see Limits
lps push                 # post types, taxonomies, role, fields, routes, hooks, theme, pages, options
python3 content/seed.py https://site.example admin "<application password>"
```

`lps push` also activates the child theme (`activateChildTheme` in `loopress.json`). The seed is idempotent: it skips terms, posts and users that already exist. A second `lps push` changes nothing, and `lps diff` reports everything in sync.

### More data

`--scale 10` or `--scale 100` writes that many copies of every trail and its reports ("Catbells from Hawes End, survey 2", ...), for load tests: 140 or 1,400 trails.

```bash
python3 content/seed.py https://site.example admin "<application password>" --scale 100
```

### The REST API

Public, read-only, under `/wp-json/loopress-api/v1/`:

- `trails`: every walk. Filters `valley`, `difficulty`, `feature` (term slugs), `max_km`, `q`; `sort=distance|ascent|grade|name`; `page`, `per_page` (50 at most).
- `trails/<slug>`: one walk, with its start, stages, summits and last three reports.
- `reports`: the latest condition reports (`limit`, 20 at most).

`POST reports` needs the `publish_trail_reports` capability (Trail warden, editor, administrator): `trail` (slug), `status` (`clear`, `caution`, `closed`), `note`, plus `issue` (`erosion`, `tree`, `ice`, `flood`, `works`) unless clear, and `diversion` when closed.

## Limits

- **Secure Custom Fields goes first.** On a site without it, `lps push` refuses to start: its ACF check knows only the `advanced-custom-fields` plugin, not that the same push installs Secure Custom Fields. `lps plugin push` before it avoids that.
- **`allow_in_bindings: false` on every field.** Secure Custom Fields adds that key to a field when it normalizes it, but not to the field it stores, so without it in the files `lps diff` reports every field as changed right after a push. Written in the files, both sides agree.
- **Conditional fields are not `required`.** Secure Custom Fields' REST schema treats a required field as required even when its condition hides it, so the seed could not create a circular walk without a "getting back" value. `POST /reports` checks those fields itself.
- **No rollback snapshot of the child theme.** With the two font files, the child theme is over the 1 MB a snapshot stored on the site can hold: `lps push` warns that it could not store it, and `lps theme child rollback` has nothing to go back to.
- **The capabilities of the built-in roles.** A Loopress role is a new role, so the report capabilities of administrators and editors are granted by a `user_has_cap` hook, on every request, nothing saved.

## Photos

All from Wikimedia Commons, public domain or CC0: no attribution required, credited here anyway. Cropped to 16:10 (`content/images/`) and, for the home page, resized (`theme/img/`).

| File | Source |
|------|--------|
| `content/images/catbells.jpg` | [The view of Derwentwater Lake from the Cat Bells Hike near Keswick.jpg](https://commons.wikimedia.org/wiki/File:The_view_of_Derwentwater_Lake_from_the_Cat_Bells_Hike_near_Keswick.jpg) |
| `content/images/helvellyn.jpg` | [Helvellyn, Keswick, United Kingdom (Unsplash).jpg](https://commons.wikimedia.org/wiki/File:Helvellyn,_Keswick,_United_Kingdom_(Unsplash).jpg) |
| `content/images/wasdale.jpg` | [Wast Water - Kim Greenhalgh 2015-06-04 (Unsplash).jpg](https://commons.wikimedia.org/wiki/File:Wast_Water_-_Kim_Greenhalgh_2015-06-04_(Unsplash).jpg) |
| `content/images/coniston.jpg` | [Coniston from Old Man.jpg](https://commons.wikimedia.org/wiki/File:Coniston_from_Old_Man.jpg) |
| `content/images/grasmere.jpg`, `theme/img/grasmere.jpg` | [Grasmere from Loughrigg Fell June 2025.jpg](https://commons.wikimedia.org/wiki/File:Grasmere_from_Loughrigg_Fell_June_2025.jpg) |
| `content/images/langdale.jpg` | [Great Langdale (Unsplash).jpg](https://commons.wikimedia.org/wiki/File:Great_Langdale_(Unsplash).jpg) |

## Fonts

[Fira Sans](https://fonts.google.com/specimen/Fira+Sans) ships with Twenty Twenty-Five. [Source Serif 4](https://fonts.google.com/specimen/Source+Serif+4) (latin subset, from Google Fonts) is in `theme/fonts/`. Both under the SIL Open Font License.
