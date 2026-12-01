# A lost Connection is not a failure to connect

`ConnectionException` means no Session was obtained, so nothing ran and a
retry is safe. `ConnectionLostException` means a Session was lost while in use:
work may have run, and a commit in flight may or may not have landed. #27 put
the second under the first, so a `catch (ConnectionException)` written to retry
a failed connect also caught a Broken Connection and retried half a unit of
work. `ConnectionLostException` is now a sibling of `ConnectionException`, and
both implement `OracleException`. `PoolExhaustedException` stays under
`ConnectionException`, because it also means no Session was obtained.

## Considered options

- **Keep the hierarchy and document the risk**: rejected, because the safe
  `catch` would depend on every user reading the docs and catching the
  subclass first.
