# first() keeps the parent open for its nested cursors

Oracle closes a nested cursor when its parent cursor closes, so a `first()` or
`value()` that closed the server cursor at once would hand back nested cursors
that could never be read. When the row they return holds a nested cursor, the
Cursor refuses further reads as before, but its server cursor stays open until
the Cursor and every nested cursor of that row are destroyed, or until an
explicit `close()`. One-row helpers elsewhere (SQLAlchemy, Go `QueryRow`,
Spring) free the cursor at once; we differ because a nested cursor already
holds its parent open, and a nested cursor read from the parent's row was
already promised to stay readable.

## Considered options

- **Close at once and document it, as Go's `database/sql` does**: rejected,
  because `first()` would be useless for every query with a cursor expression.
- **Fetch the nested cursors eagerly before closing, as node-oracledb does by
  default**: rejected as the default, because it reads every nested row into
  memory even when they are never used, and the same cell would behave
  differently under `first()` and `all()`. It may return as an explicit option
  for rows that must outlive the server, such as rows put in a cache or a
  queue.

## Consequences

A row kept from `first()` keeps a server cursor open for as long as the row
holds its nested cursors, which counts against `open_cursors`.
