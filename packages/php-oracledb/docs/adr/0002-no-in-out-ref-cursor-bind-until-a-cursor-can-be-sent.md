# No IN OUT REF CURSOR bind until a Cursor can be sent

Every type has an IN, an OUT and an IN OUT bind class, except REF CURSOR, which
has only `Out\RefCursor`. Sending a Cursor to the server is not supported yet,
so an IN OUT REF CURSOR bind could only send NULL, which is what
`Out\RefCursor` already does. The IN OUT mode belongs to the PL/SQL parameter,
not to the bind, so `Out\RefCursor` binds an `IN OUT SYS_REFCURSOR` parameter
as well. `InOut\RefCursor` arrives with sending a Cursor, taking the Cursor as
a required argument. Adding it then breaks no one, while shipping it now would
fix a signature before that design exists.

## Considered options

- **`InOut\Cursor` taking `?Statement\Cursor`, throwing for any value**:
  rejected, because its signature promised a value that always failed.
- **A constructor with no parameter**: rejected, because PHP drops extra
  constructor arguments silently, so `new InOut\RefCursor($cursor)` would
  send NULL and lose the Cursor without an error.
