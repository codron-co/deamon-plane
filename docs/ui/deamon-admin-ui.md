# Plane panel and the Deamon CMS admin design

Plane draws its panel with the same design as the Deamon CMS admin: same tokens, sidebar, header,
cards, tables, forms, menus, icons and sign-in page. The CMS is the source; Plane never forks it.

## Files

| File | What | Edited by hand |
|---|---|---|
| `public/css/deamon/{tokens,base,shell,components,pages,auth}.css` | CMS `resources/css/admin/ui/*` | no |
| `public/js/deamon/ui-shell.js` | CMS sidebar, dropdowns, tooltips, theme switch | no |
| `public/css/ops.css`, `ops-ui.css`, `plane-refresh.css` | Layout of Plane's own screens, on the CMS tokens | yes |
| `public/css/plane-admin.css` | Maps `ops-*` / `plane-*` classes to the CMS look. Loaded last | yes |
| `resources/views/layouts/partials/{sidebar,header,theme-boot,ops-styles}.blade.php` | Shell markup | yes |
| `resources/views/layouts/auth.blade.php` | Sign-in layout | yes |
| `app/Support/OpsNavigation.php` | Menu groups, active state, top links | yes |

Sheet order is fixed in `ops-styles.blade.php`. A new Plane rule goes to `plane-admin.css`.

## Taking a CMS change

```bash
node tools/sync-deamon-ui.mjs <deamon checkout>           # write
node tools/sync-deamon-ui.mjs <deamon checkout> --check   # compare only
```

Each file starts with the CMS commit it came from. Review the panel after a sync.

## Rules

- Colours come from tokens (`--card`, `--border`, `--muted-foreground`, `--success-text` …). No hex values.
- Icons: `<x-ops.icon name="…">`, Lucide files in `resources/svg/lucide`. Add the SVG there.
- Secondary controls are icon buttons (`.ops-icon-btn`) with `aria-label` and `title`.
- Forms: `.ops-form-stack` draws each section as a card, with its actions on the card foot.
- Lists: `data-ops-list` with a `_region` view and `ListFragment`, so filters do not reload the page.
- No label above a page title, and no title twice.

## Appearance

`light`, `semidark` (default), `dark` and `system`, saved on the account (`users.appearance`) and
mirrored to `localStorage.theme`. `theme-boot` sets the class before the first paint. The migration
`2026_12_28_200000_default_ops_appearance_to_semidark` moves accounts from the old default `dark` once.

## Where Plane differs on purpose

- Light tones of small coloured text are one step darker than in the CMS (`html:not(.dark)` at the end of
  `plane-admin.css`): the CMS values measure 2.9 to 4.4 to 1 on chips, the panel needs 4.5 to 1.
- The mail customer portal (`mp-*`), the payment pages and mail templates keep the CoMail look. They
  are customer screens.
- The CMS right-click menu belongs to its media library and design editor; Plane has neither.

## Licences

See [THIRD_PARTY_LICENSES.md](THIRD_PARTY_LICENSES.md): OrbynAdmin and Shadcn Admin (MIT), Lucide (ISC).
The Geist fonts load from Google Fonts (SIL Open Font License 1.1).
