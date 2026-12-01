# Known limitations

What v1 does differently from what you might expect, and what it does not do
yet. Anything not supported fails loudly, with `UnsupportedException` or a
server error, unless this page says otherwise.

## Sessions and the Pool

- A pooled Session keeps its package state, `ALTER SESSION` settings (NLS
  included) and DBMS_OUTPUT enabled through raw SQL for its next user. Use
  `standalone: true` when that matters ([details](sessions.md#what-a-release-does-not-reset)).
- After a PHP fatal error (memory or time limit), no destructor runs, so
  unread output enabled with `enableOutput()` stays with the pooled Session.
  The next user's `enableOutput()` still starts empty.
- The Session time zone is set when the Session is created, and PHP's
  default zone is part of the Pool key: after `date_default_timezone_set()`,
  the next `connect()` uses a separate Pool for the new zone; Connections
  already open keep theirs. An application that switches zones per request
  gets one Pool per zone, each with its own `maxConnections`, so a process
  can hold up to `maxConnections` Sessions per zone it has used within
  `oracledb.pool_idle_timeout` (600 s by default). TIMESTAMP
  WITH LOCAL TIME ZONE values are converted with PHP's default zone at fetch
  time.
- An idle Pool is closed only by a later `connect()`, at most once a minute:
  a process that stops connecting keeps its Pools until it ends. Inside a
  Pool still in use, idle Sessions are never closed; it keeps as many as it
  ever needed at once.
- DRCP gives no gain under PHP-FPM yet: the client does not release the DRCP
  server between uses, so each worker's idle Sessions keep theirs.
- An unreachable host fails after `connectTimeout` plus about one second.
- Rows a Cursor already received are still served after its Connection
  breaks; the next fetch fails.

## Timeouts

- The Call timeout bounds each wait for the server on the network (a socket
  read or write), not a whole Round trip: a response that arrives in many
  packets, each within the limit, can take longer in total.
- `Options`' `timeout` covers the statement and its fetches. Describing
  an Object type on its first use in a Session and the `commit()` /
  `rollback()` Round trips run under the Connection's `callTimeout` instead.

## Connecting

- TLS checks the server certificate against the host name, never its DN.
  Trust for public CAs comes from CA roots bundled in the extension, not from
  the operating system's store.
- Autonomous Database `tnsnames.ora` entries carry
  `(security=(ssl_server_dn_match=yes))`, which is rejected: remove it. One-way
  TLS to Autonomous Database is untested against a real instance.
- The database's national character set must be AL16UTF16 (the default).

## Running SQL

- `?` placeholders are not supported; a `?` reaches the server as a syntax
  error.
- The Fetch size of a REF CURSOR, a nested Cursor or an Implicit result is
  its Execution's; it cannot change afterwards. `first()` and `value()` still
  bring a whole `fetchSize` batch.
- Two columns with the same name in an Implicit result, under
  `RowShape::Assoc`, make the whole Execution throw.
- A cursor cannot be passed back as IN.
- Under Autocommit, a PL/SQL block (every `procedure()` and `function()`)
  and a statement with OUT binds cost one more Round trip than DML without
  them: they run without the commit, which is sent once what they gave back
  was read, so a failed call never commits. A failed one costs one more
  Round trip too, the rollback.
- Under Autocommit, `SELECT … FOR UPDATE` commits as it runs and loses its
  locks at once; a later fetch from it fails with ORA-01002. Lock rows inside
  a transaction.

## Binds

- `Out\Char` and `Out\NChar` behave like `Out\Varchar`. A PL/SQL
  `CHAR` or `NCHAR` parameter declared without a length takes its length from
  the bind, so its OUT value comes back blank-padded to 32767 bytes (16383
  characters for NCHAR).
- `In\Date` with a value travels as a TIMESTAMP: compared with an indexed
  DATE column, it can keep the index from being used. Write
  `cast(:value as date)`. Likewise `In\TimestampLtz` travels as a
  TIMESTAMP WITH TIME ZONE in UTC. Sending their own types is planned for
  later.
- `Varchar`, `Char`, `NVarchar`, `NChar` and `Raw` binds over 32767 bytes
  throw `UnsupportedException`: use `In\Clob` or `In\Blob`. Writing
  more than 32767 bytes into a LONG or LONG RAW column is not supported yet,
  and a plain string over 32767 bytes into a LONG column fails with the
  server's ORA-22835.
- `In\TimestampTz` refuses a `DateTimeInterface` whose offset has seconds
  (a historical LMT zone) or exceeds ±15:59.
- A stream bound with `In\Clob`, `In\NClob` or `In\Blob` is read to
  its end, never rewound or closed. `new In\Clob('')` is an empty LOB, not NULL.
- A LOB bind, or a string over 32767 bytes, costs one Round trip plus one per
  MiB before the statement's own. Its temporary LOB lives while any Cursor or
  `Lob` born of that Execution does.
- A double-quoted placeholder (`:"Total"`) works in SQL, keyed without the
  quotes (`['Total' => …]`), but not in a PL/SQL block, where the server
  refuses it with PLS-00103 (oci8 too). Write `:total` there.

## Array DML

- A PL/SQL block in `runMany()` gets no per-row errors: it stops at its first
  failing row with that row's server error, and nothing is applied.
- A placeholder written twice in the statement is not supported.
- `''` in a column that became CLOB binds as NULL. Each CLOB cell costs one
  Round trip plus one per MiB.
- A block returning Implicit results is refused only after it ran (its work
  is undone, never committed).
- Over 65535 failing rows, the exception carries no row list.
- A failed call costs one more Round trip under Autocommit (the rollback);
  inside a transaction every call costs two (the savepoint and the execute).
- Under Autocommit, a PL/SQL block costs one more Round trip than DML: it
  runs without the commit, which is sent once the call succeeded, so a
  failed call never commits.

## Values

- NUMBER strings differ from oci8's: `'0.5'`, not `'.5'`.
- A DATE or TIMESTAMP Wall clock that falls in a daylight-saving gap of PHP's
  default zone is shifted by PHP. `TemporalMode::String` gives the stored text.
- A TIMESTAMP WITH TIME ZONE stored with a region name, `CURRENT_TIMESTAMP`
  included, comes back as the right Instant in UTC, not in its region.
- A database whose `DBTIMEZONE` is a region name cannot fetch TIMESTAMP WITH
  LOCAL TIME ZONE values.
- With `LobMode::Inline`, a LOB too large for `memory_limit` throws
  `UnsupportedException`, and so does a `Lob` chunk (up to 1 MiB of bytes
  or code units) that `memory_limit` cannot hold. Both count PHP's real
  memory use (`memory_get_usage(true)`) plus 2 MiB for the allocator's next
  chunk, so they refuse a little before PHP's own fatal error would.
- A row of a query, a REF CURSOR, a nested `CURSOR()` or an Implicit result
  brings up to 32767 characters (CLOB, NCLOB) or bytes (BLOB) of each LOB with
  it, read or not. A larger LOB, and every non-empty LOB of an OUT bind, costs
  Round trips when read: one more under `LobMode::Inline`.
- BFILE and XMLTYPE columns are described, but fetching any of their values,
  NULL included, throws `UnsupportedException`. A query with an XMLTYPE
  column is executed twice (one extra Round trip): mind functions with side
  effects in such a query.
- A `Lob` reads in one pass: once read, `contents()` gives `''`.
- A large LOB reads slower than with oci8: a 16 MiB BLOB takes about twice
  oci8's time (0.5×), far from the goal of being 2× faster.
  `(SDU=65535)` in the `dsn` brings it to about 0.65×
  ([Packet size](connecting.md#packet-size-sdu)).

## JSON and VECTOR

- JSON key order is not kept, and `{}` and `[]` both decode to `[]`.
- A DATE inside JSON comes back as a TIMESTAMP.
- `In\Json` cannot produce JSON's extended RAW, INTERVAL, BINARY_DOUBLE or
  VECTOR scalars, so a fetched JSON value holding them may not bind back
  unchanged. Text must be valid UTF-8.
- A JSON column holding an OSON id fails with `UnsupportedException`.
- A sparse VECTOR has at most 65535 non-zero values and is never BINARY.

## Objects, Collections and Associative arrays

- An Object type's description is cached per Session and never refreshed.
  After `ALTER TYPE`, a Session that described the type before the change
  fails to read or bind its values until the Session ends, also for the
  next users of a pooled Session: `QueryException`, or `UsageException` for
  an attribute it does not know. Sessions opened after the change read and
  bind the new shape.
- Nested tables and VARRAYs are both `Collection`, and the client never
  checks a VARRAY's limit.
- `RETURNING … INTO` a nested table column fails with
  `UnsupportedException`, in SQL and in a PL/SQL block: the server sends a
  reference to the stored rows instead of the elements. Select the column
  afterwards.
- Types reached through a public synonym do not resolve: write the owner,
  `SYS.ODCINUMBERLIST`.
- An Associative array is never NULL in PL/SQL: `new In\Indexed($type, null)`
  arrives as an empty one.
- CHAR and NCHAR attributes bound in an Object are stored unpadded.
- Attribute lengths are checked in bytes from the type's description: a
  `VARCHAR2(10 CHAR)` attribute accepts up to 40 bytes before the server sees
  it.
- Attributes of type LOB, BFILE, REF, JSON, VECTOR, LONG or XMLTYPE, a
  subtype instance and a TIMESTAMP WITH TIME ZONE attribute holding a region
  name fail loudly. TIMESTAMP WITH LOCAL TIME ZONE attributes were only
  checked on a database whose `DBTIMEZONE` is `+00:00`.

## Not in v1

**Later:** a cursor passed as IN, per-row affected counts in Array DML, a
"keep the valid rows" Array DML mode, BFILE and XMLTYPE values, LONG binds
over 32767 bytes, cancelling a Call, privileged connects (SYSDBA…),
changing a password, LOB writes through a Locator and random-access LOB
reads, savepoint nesting, `inTransaction()`, deadlock retry, a `size:` on
binds, `@dblink` in Call names, Easy Connect Plus parameters, Column `domain`
and `annotations`, DB operation tracing (`dbOp`), a per-Execution Statement
cache opt-out, AQ, CQN, SODA, two-phase commit, sessionless transactions,
scrollable cursors, sharding, Application Continuity, async, and Oracle
Database 19c / 21c.

**Never on this Backend:** `INDEX BY VARCHAR2` Associative arrays,
the opaque types `SYS.ANYDATA`, `SYS.ANYTYPE` and `SYS.ANYDATASET`, and
Native Network Encryption, Kerberos, RADIUS, LDAP,
external authentication, SEPS, TAF and FAN.
