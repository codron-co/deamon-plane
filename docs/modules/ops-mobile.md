# Small screens

`public/css/ops-mobile.css` (loaded last) and `public/js/ops-mobile.js` hold the behaviour every ops page shares below 1024px. Views need no extra markup.

## Tables

Every `table.ops-table` shows one card per row at 760px and below, and up to 1024px when it is wider than its box. The script reads the column names from the header and gives each cell a role (`data-cell`):

| Role | Cell | In the card |
|---|---|---|
| `title` | the one with `.site-name`, else the first plain text | first line |
| `status` | last cell that is only a `.status-chip` | next to the title |
| `note` | a chip with a reason under it | full line |
| `meta` | everything else | half a line, column name above |
| `field` | has an input or spans columns | full line |
| `actions` | row buttons | last line |
| `empty`, `repeat` | a dash; a link to where the row already goes | hidden |

On a `td`: `is-secondary` leaves a cell out of the card, `is-wide` gives it a full line. Tables with their own card layout are listed in `OWN_LAYOUT`. Without the script a table scrolls sideways.

## The rest

- Tab strips, segments and tables that scroll fade at the side that has more (`data-more`); the active tab is brought into view.
- A menu (`data-ops-action-menu`) that would open past an edge is moved back inside.
- Background tasks start folded below 1024px and give way to the bulk bar and to open menus.
- Buttons, fields and tabs are at least 40px high on a phone.

- `public/js/ops-folds.js` runs the settings sections (a link, the search box or the address hash opens one), the module groups of the package forms and the file pickers.

The cards of `.site-packages-table` and `.market-table` are laid out in CSS alone; there `is-blank`, `is-status`, `is-plain`, `is-end` and `is-wide` on a `td` place a cell.

Rules for one page go in the same stylesheet, inside a max-width query.
