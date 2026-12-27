# Events List layouts and regression checks

Edit an Events List menu item and open **Display options**. Choose **Available layouts**.

- Leave the list empty to keep the current classic or responsive template.
- Choose one layout, such as Cards, for a fixed display without buttons.
- Choose several to enable switching. Only selected layouts available in the active site template are used. **Initial layout** falls back to the first available layout. The built-in order is Table, Rows, Cards, Agenda.
- **Remember visitor selection** stores a preference per site path and menu item in this browser. Unavailable preferences are ignored. Without JavaScript, the initial layout remains usable.
- **Cards per row** is a maximum at narrow widths. **Card image ratio** controls cropping. Event images still follow the JEM image setting.
- Agenda groups consecutive events by start date. Use date ordering for a chronological agenda.

Filters, sorting and pagination belong to the menu. Switching layouts does not refetch the events. Each enabled layout adds some markup to the response. Inactive layouts stay in HTML templates until selected. Load more appends a batch to each layout.

## Add a layout to a site template

Copy `components/com_jem/layouts/eventslist/rows.php` to
`templates/YOUR_TEMPLATE/html/layouts/com_jem/eventslist/compact.php`.
Keep the name `rows.php` instead to override Rows. Edit the copy and reopen the menu item. Select **Compact** together with any other layouts. No component edit is required.

Use lowercase names starting with a letter, followed by letters, digits, hyphens or underscores. Start helper filenames with an underscore to exclude them. An optional language override such as `COM_JEM_EVENTSLIST_COMPACT` supplies the label. The editor lists layouts from all site templates. The frontend resolves the active template first, then its parent and then the component. If no selection can be resolved, JEM keeps the existing layout.

Each file renders only the results. Full Joomla views and layouts with their own filters are separate. On the first render, output the sorting controls and one element with `data-jem-results`. On incremental requests emit just its children. The shared renderer supplies these variables.

- `$initial` indicates the first render.
- `$sorting`, `$headers` and `$emptyText` provide sort links, table header labels and the empty message.
- `$events` contains prepared HTML fields keyed by name, CSS classes and optional month headings. Only show fields present in `$event['fields']`. Keep the class `row-month` on month headings.
- For day grouping use `$event['dayKey']`, `$event['day']` and `$event['time']`. See Agenda for the `data-jem-day` marker used to merge consecutive pages.

Scope styles to the layout and avoid duplicate element IDs. Test with no events, two consecutive batches and a restricted event.

## Manual checks

1. Compare an existing menu with an empty selection against its previous rendering.
2. Select Cards alone and confirm that no switcher appears, even with a saved preference for Table.
3. Enable Table, Rows, Cards and Agenda. Apply a filter, sort, load a second batch, then switch between layouts. Verify that every layout contains the same visible events.
4. Split one date across two batches. Check that Agenda shows a single heading for that date.
5. Add Compact as a fifth layout, select it, then change to a template without Compact. Verify that the remaining layouts work.
