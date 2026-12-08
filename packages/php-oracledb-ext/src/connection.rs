//! `Rajska\Oracle\Database\Extension\Connection`: one Session on loan from the
//! process's Pool for its key (or a Standalone one), and the statements run
//! on it (spec #32 §14).

use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::{Arc, Mutex, MutexGuard, Weak};
use std::time::{Duration, Instant};

use ext_php_rs::boxed::ZBox;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendClassObject, ZendHashTable};
use ext_php_rs::zend::{CatchError, bailout, try_catch};
use oracledb::{DbObjectType, ExecResult};

use crate::array_dml;
use crate::bind::{Binds, Matched, put};
use crate::cursor::NativeCursor;
use crate::error::{Error, Kind, run, run_seeing};
use crate::input::Fields;
use crate::lob::{self, LobSlot};
use crate::object::{self, Path};
use crate::options::Options;
use crate::pool::{self, Lease, PoolKey, lock};
use crate::session::{Settings, Tracing};

/// The keys of `$pool`: the Pool-key fields of `ConnectionConfig`.
const POOL_KEYS: &[&str] = &[
    "dsn",
    "user",
    "password",
    "proxyUser",
    "walletLocation",
    "walletPassword",
    "configDir",
    "connectTimeout",
    "drcpConnectionClass",
    "maxConnections",
    "acquireTimeout",
    "pingInterval",
    "statementCacheSize",
    "standalone",
];

/// SQL starting with this runs into a panic, in debug builds only: the
/// test-only hook for Errors 15 (spec #32 §12, Panics).
#[cfg(debug_assertions)]
const PANIC_HOOK: &str = "/* oracledb: panic */";

/// Where a native cursor lives: shared by its `Cursor` object and the
/// Cursors nested in it and, weakly, by its Connection, which empties it on
/// Release. A query, a REF CURSOR and a nested `CURSOR()` each have one.
pub type CursorSlot = Mutex<Option<oracledb::Cursor>>;

/// What a Connection and its Cursors share: the Session, on loan until
/// Release (`close()`, or the last of them going).
pub struct ConnState {
    inner: Mutex<Inner>,
    /// The Connection's own Call timeout (`$session`), in effect between
    /// executes; `None` is no limit.
    call_timeout: Option<Duration>,
    /// Every native cursor opened on this Connection and still alive. A
    /// lock of its own: a cursor registers while the Session is in use.
    cursors: Mutex<Vec<Weak<CursorSlot>>>,
    /// Every native LOB read from this Connection and still alive.
    lobs: Mutex<Vec<Weak<LobSlot>>>,
}

struct Inner {
    /// `None` once released.
    lease: Option<Lease>,
    /// Set by the first error that lost the Session, for good.
    broken: Option<Broken>,
    /// A call of this Connection failed: the server's report of its
    /// transaction may not have reached the client (a break, a response the
    /// crate could not read), so Release rolls back whatever it says.
    failed: bool,
}

/// The error that made the Connection Broken.
struct Broken {
    code: i32,
    message: String,
}

impl ConnState {
    pub fn new(lease: Lease, call_timeout: Option<Duration>) -> Self {
        Self {
            inner: Mutex::new(Inner {
                lease: Some(lease),
                broken: None,
                failed: false,
            }),
            call_timeout,
            cursors: Mutex::new(Vec::new()),
            lobs: Mutex::new(Vec::new()),
        }
    }

    fn inner(&self) -> MutexGuard<'_, Inner> {
        // A panic while holding the lock leaves the state as it was; the
        // panic itself makes the Connection Broken.
        lock(&self.inner)
    }

    /// The Session, or why this Connection cannot be used: released or
    /// inherited by a forked child (`usage`), then Broken
    /// (`connection_lost`).
    ///
    /// A forked child's copy shares the parent's socket: whatever it sent
    /// would mix with the parent's calls and join the parent's transaction.
    fn lease(inner: &Inner) -> Result<&Lease, Error> {
        let lease = inner
            .lease
            .as_ref()
            .ok_or_else(|| Error::usage("The Connection is closed."))?;
        if lease.is_inherited() {
            return Err(Error::usage(
                "The Connection was opened by another process; connect again in this one.",
            ));
        }
        match &inner.broken {
            Some(broken) => Err(Error::broken(broken.code, &broken.message)),
            None => Ok(lease),
        }
    }

    /// Describes an Object or Collection type on the Session, which keeps
    /// the description (see [`object::describe`]).
    pub fn describe(&self, what: &Path<'_>, lookup: &str) -> Result<Arc<DbObjectType>, Error> {
        let inner = self.inner();
        let lease = Self::lease(&inner)?;
        object::describe(lease.session(), lease.notes(), what, lookup)
    }

    /// Fails if the Connection is released or Broken.
    pub fn ensure_usable(&self) -> Result<(), Error> {
        Self::lease(&self.inner()).map(|_| ())
    }

    /// Runs `f` on the Session, or fails if the Connection is released or
    /// Broken.
    pub fn with<T>(
        &self,
        f: impl FnOnce(&oracledb::Connection) -> Result<T, Error>,
    ) -> Result<T, Error> {
        let inner = self.inner();
        f(Self::lease(&inner)?.session())
    }

    /// Runs `f`, whose Round trips each get the Call timeout `limit`, then
    /// puts the Connection's own back (spec #32 §10). A Round trip over it
    /// fails as `timeout`; when the server ignored the break, the Session is
    /// lost too, and the Connection becomes Broken.
    ///
    /// Between calls the Session holds the Connection's own timeout (the
    /// crate clears it when the Pool gets the Session back, and `connect()`
    /// sets a configured one), so a `limit` equal to it changes nothing: the
    /// usual case, no limit at all, costs no syscall.
    pub fn timed<T>(
        &self,
        limit: Option<Duration>,
        f: impl FnOnce() -> Result<T, Error>,
    ) -> Result<T, Error> {
        let own = limit == self.call_timeout;
        if !own {
            self.with(|session| Ok(session.set_call_timeout(limit)?))?;
        }
        let started = Instant::now();
        let result = f();
        if !own {
            // Fails only once the Session is gone: nothing left to restore.
            let _ = self.with(|session| Ok(session.set_call_timeout(self.call_timeout)?));
        }
        result.map_err(|e| match limit {
            Some(limit) if e.kind() == Kind::Timeout => Error::timeout(limit, false),
            // The crate tells an ignored break only as "unable to recover":
            // a lost Session after the whole limit went by is that.
            Some(limit) if e.kind() == Kind::ConnectionLost && started.elapsed() >= limit => {
                Error::timeout(limit, true)
            }
            _ => e,
        })
    }

    /// Registers a native cursor of this Connection, so Release can drop it.
    pub fn register(&self, cursor: oracledb::Cursor) -> Arc<CursorSlot> {
        let slot = Arc::new(Mutex::new(Some(cursor)));
        let mut cursors = lock(&self.cursors);
        cursors.retain(|cursor| cursor.strong_count() > 0);
        cursors.push(Arc::downgrade(&slot));
        slot
    }

    /// Registers a native LOB of this Connection, so Release can drop it:
    /// its locator must not outlive the loan of the Session.
    pub fn register_lob(&self, lob: oracledb::Lob) -> Arc<LobSlot> {
        let slot = Arc::new(Mutex::new(Some(lob)));
        let mut lobs = lock(&self.lobs);
        lobs.retain(|lob| lob.strong_count() > 0);
        lobs.push(Arc::downgrade(&slot));
        slot
    }

    /// Runs a native method body of this Connection or of one of its
    /// Cursors or Lobs (see [`run`]). An error that lost the Session, a
    /// panic, or a PHP fatal error makes the Connection Broken. The fatal
    /// error then goes on as PHP raised it.
    pub fn run<T>(&self, body: impl FnOnce() -> Result<T, Error>) -> PhpResult<T> {
        let seen = |e: &Error| self.note_failure(e);
        match try_catch(AssertUnwindSafe(|| run_seeing(body, seen))) {
            Ok(result) => result,
            Err(CatchError::Bailout) => {
                self.note_failure(&Error::bailout());
                // SAFETY: re-raises the bailout just caught to the engine's
                // own catch point, as ext-php-rs's handlers do; nothing on
                // this frame needs dropping.
                unsafe { bailout() }
            }
            Err(e) => run_seeing(|| Err(Error::internal(e)), seen),
        }
    }

    fn note_failure(&self, e: &Error) {
        let mut inner = self.inner();
        inner.failed = true;
        if e.is_connection_lost() {
            inner.broken.get_or_insert_with(|| Broken {
                code: e.code(),
                message: e.message().to_string(),
            });
        }
    }

    /// Release (spec #32 §11), once; it never fails and never commits:
    /// 1. drops every native cursor and LOB, so their closes queue on the
    ///    Session;
    /// 2. rolls back (C14: here, outside the Pool's mutex), carrying those
    ///    closes, unless the server reported no transaction open at the end
    ///    of the Session's last call (#78) and no call of this Connection
    ///    failed: then the closes ride on the Session's next Round trip;
    /// 3. returns the Session to the Pool (or logs it off), or discards it
    ///    if the Connection is Broken or the rollback failed.
    ///
    /// A panic in it is swallowed: Release runs in `close()` and in PHP's
    /// free handler, and neither may throw.
    fn release(&self) {
        let _ = catch_unwind(AssertUnwindSafe(|| self.end_loan()));
    }

    fn end_loan(&self) {
        let (lease, broken, failed) = {
            let mut inner = self.inner();
            let Some(lease) = inner.lease.take() else {
                return;
            };
            (lease, inner.broken.is_some(), inner.failed)
        };
        let cursors = std::mem::take(&mut *lock(&self.cursors));
        for cursor in cursors.iter().filter_map(Weak::upgrade) {
            // The crate's statement drop panics on a poisoned lock: that
            // must not stop the Release.
            let _ = catch_unwind(AssertUnwindSafe(|| lock(&cursor).take()));
        }
        let lobs = std::mem::take(&mut *lock(&self.lobs));
        for lob in lobs.iter().filter_map(Weak::upgrade) {
            let _ = catch_unwind(AssertUnwindSafe(|| lock(&lob).take()));
        }
        // The transaction is the parent's: the Lease leaks without a word.
        if lease.is_inherited() {
            return;
        }
        // A Broken Session is rolled back too, then dropped from its Pool.
        // Otherwise the server's own report decides (TTC end-of-call
        // status), never Core's idea of the transaction.
        let session = lease.session();
        let open = broken || failed || session.transaction_in_progress().unwrap_or(true);
        let rolled_back = !open || session.rollback().is_ok();
        if broken || !rolled_back {
            lease.discard();
        } else {
            drop(lease);
        }
    }
}

impl Drop for ConnState {
    /// The last native reference is gone (the Connection and all its
    /// Cursors): Release, in the native free path.
    fn drop(&mut self) {
        self.release();
    }
}

/// Reads `$pool` into the Pool key, borrowing its strings: the registry
/// copies them only for a key other than its last one.
fn read_pool<'a>(pool: &'a ZendHashTable, time_zone: &'a str) -> Result<PoolKey<&'a str>, Error> {
    let fields = Fields::new("$pool", pool, POOL_KEYS)?;
    Ok(PoolKey {
        dsn: fields.string("dsn")?,
        user: fields.string("user")?,
        password: fields.string("password")?,
        proxy_user: fields.optional_string("proxyUser")?,
        wallet_location: fields.optional_string("walletLocation")?,
        wallet_password: fields.optional_string("walletPassword")?,
        config_dir: fields.optional_string("configDir")?,
        connect_timeout: fields.int("connectTimeout")?,
        drcp_connection_class: fields.optional_string("drcpConnectionClass")?,
        max_connections: fields.int("maxConnections")?,
        acquire_timeout: fields.int("acquireTimeout")?,
        ping_interval: fields.int("pingInterval")?,
        statement_cache_size: fields.int("statementCacheSize")?,
        standalone: fields.bool("standalone")?,
        time_zone,
    })
}

/// PHP's default time zone, by name, as `date_default_timezone_get()` gives
/// it: the Session time zone (spec #32 §8, C20). Read on every `connect()`
/// (part of the Pool key), so straight from ext/date, without calling a PHP
/// function by name.
fn default_time_zone() -> Result<String, Error> {
    /// ext/date's `timelib_tzinfo`, whose first field is the zone's name.
    #[repr(C)]
    struct TzInfo {
        name: *const std::ffi::c_char,
    }
    unsafe extern "C" {
        /// `PHPAPI timelib_tzinfo *get_timezone_info(void)` (php_date.h):
        /// what `date_default_timezone_get()` reads; NULL after throwing.
        fn get_timezone_info() -> *const TzInfo;
    }
    // SAFETY: ext/date is always compiled in; the zone it returns is cached
    // for the request, and its name is copied before anything else runs.
    let name = unsafe { get_timezone_info().as_ref() }
        .filter(|info| !info.name.is_null())
        .and_then(|info| unsafe { std::ffi::CStr::from_ptr(info.name) }.to_str().ok())
        .ok_or_else(|| Error::unsupported("PHP's default time zone cannot be read."))?;
    Ok(name.to_string())
}

#[php_class]
#[php(name = "Rajska\\Oracle\\Database\\Extension\\Connection")]
#[php(flags = ClassFlags::Final)]
pub struct NativeConnection {
    state: Arc<ConnState>,
}

#[php_impl]
impl NativeConnection {
    /// Gets a Session from the process's Pool for `$pool`, the whole array
    /// being the Pool key (created on first use), or opens a Standalone one
    /// when `standalone` is true. `$pool` holds the Pool-key fields of
    /// `ConnectionConfig` (durations in ms); `$session` holds `tracing` and
    /// `callTimeout`.
    #[php(sensitive(pool))]
    pub fn connect(pool: &ZendHashTable, session: &ZendHashTable) -> PhpResult<Self> {
        run(|| {
            let time_zone = default_time_zone()?;
            let key = read_pool(pool, &time_zone)?;
            let settings = Settings::read(session)?;
            let lease = pool::acquire(&key)?;
            // Overwrites what the Session's previous Connection left.
            settings.apply(lease.session())?;
            Ok(Self {
                state: Arc::new(ConnState::new(lease, settings.call_timeout)),
            })
        })
    }

    /// Runs one statement:
    /// `['rowCount' => int, 'cursor' => ?Cursor, 'outValues' => array,
    ///   'implicitResults' => list<Cursor>, 'warning' => ?string]`.
    #[php(sensitive(binds))]
    pub fn execute(
        &self,
        sql: &str,
        binds: &ZendHashTable,
        options: &ZendHashTable,
    ) -> PhpResult<ZBox<ZendHashTable>> {
        self.run_statement(sql, binds, options, false)
    }

    /// Runs a query, as `execute()` does. Any other statement is refused
    /// once parsed, before it runs.
    #[php(sensitive(binds))]
    pub fn query(
        &self,
        sql: &str,
        binds: &ZendHashTable,
        options: &ZendHashTable,
    ) -> PhpResult<ZBox<ZendHashTable>> {
        self.run_statement(sql, binds, options, true)
    }

    /// Runs one DML statement or PL/SQL block once per row of binds, every
    /// row in one execute (see [`array_dml`]):
    /// `['rowCount' => int, 'outValues' => array<string, list<list<mixed>>>]`,
    /// each OUT bind giving one list per row. When rows fail, none is
    /// applied, and the error (kind `array_dml`) lists every one of them.
    #[php(sensitive(rows))]
    pub fn execute_many(
        &self,
        sql: &str,
        rows: &ZendHashTable,
        options: &ZendHashTable,
    ) -> PhpResult<ZBox<ZendHashTable>> {
        self.state.run(|| {
            let options = Options::read(options)?;
            let outcome = array_dml::execute(&self.state, sql, rows, &options)?;
            let mut result = ZendHashTable::with_capacity(2);
            result
                .insert(
                    "rowCount",
                    i64::try_from(outcome.row_count).unwrap_or(i64::MAX),
                )
                .map_err(put)?;
            result
                .insert("outValues", outcome.out_values)
                .map_err(put)?;
            Ok(result)
        })
    }

    pub fn commit(&self) -> PhpResult<()> {
        self.state
            .run(|| self.state.with(|session| Ok(session.commit()?)))
    }

    pub fn rollback(&self) -> PhpResult<()> {
        self.state
            .run(|| self.state.with(|session| Ok(session.rollback()?)))
    }

    /// Replaces the whole tracing set (`module`, `action`,
    /// `clientIdentifier`, `clientInfo`), with no Round trip.
    pub fn trace(&self, tracing: &ZendHashTable) -> PhpResult<()> {
        self.state.run(|| {
            let tracing = Tracing::read("$tracing", tracing)?;
            self.state.with(|session| tracing.apply(session))
        })
    }

    /// The Server version from the connect handshake: five parts.
    pub fn server_version(&self) -> PhpResult<String> {
        self.state.run(|| {
            self.state
                .with(|session| Ok(session.version()?.to_string()))
        })
    }

    /// Release, now: the Connection's Cursors stop working, the transaction
    /// rolls back, and the Session goes back to its Pool (or is discarded,
    /// if Broken). Idempotent; never throws for a failed rollback.
    pub fn close(&self) -> PhpResult<()> {
        run(|| {
            self.state.release();
            Ok(())
        })
    }
}

/// Rolls back the work of a call under Autocommit whose commit was put off,
/// then gives back `e`. A Session already lost has nothing to undo.
fn undo(state: &ConnState, e: Error) -> Error {
    if e.is_connection_lost() {
        return e;
    }
    match state.with(|session| Ok(session.rollback()?)) {
        Ok(()) => e,
        // The work may still be there: that failure is the one to report.
        Err(failure) => failure,
    }
}

impl NativeConnection {
    fn run_statement(
        &self,
        sql: &str,
        binds: &ZendHashTable,
        options: &ZendHashTable,
        query_only: bool,
    ) -> PhpResult<ZBox<ZendHashTable>> {
        self.state.run(|| {
            let options = Options::read(options)?;
            // Types are described here, outside the Session's lock: reading
            // the binds may run PHP code.
            let mut binds = Binds::read(binds, &|what, lookup| self.state.describe(what, lookup))?;
            let mut implicit = Vec::new();
            // `prefetch: false` builds a query whose execute fetches no row,
            // outside the Statement cache.
            let build = |session: &oracledb::Connection, prefetch: bool, commit: bool| {
                let builder = session.statement(sql)?;
                let builder = if commit { options.commit(builder) } else { builder };
                let builder = builder
                    .fetch_array_size(options.fetch_size)
                    // One row more than a batch: the server reports the end
                    // of the rows only when asked for more than there are,
                    // so a query of up to fetchSize rows costs one Round
                    // trip. Every batch after it is still one Round trip.
                    .prefetch_rows(if prefetch {
                        options.fetch_size.saturating_add(1)
                    } else {
                        0
                    })
                    // LOB columns as locators: otherwise the crate redefines
                    // them as LONG / LONG RAW and the describe loses the type.
                    .fetch_lobs()
                    // With their first characters or bytes, in the rows of the
                    // statement and of the cursors it returns (fork patches
                    // #74, #75).
                    .lob_prefetch_size(lob::PREFETCH);
                let builder = if prefetch {
                    builder
                } else {
                    builder.exclude_from_cache()
                };
                Ok::<_, Error>(builder.build()?)
            };
            let prepare = |session: &oracledb::Connection, commit: bool| {
                #[cfg(debug_assertions)]
                if sql.starts_with(PANIC_HOOK) {
                    panic!("injected through the test hook");
                }
                build(session, true, commit)
            };
            let execute = |session: &oracledb::Connection,
                           mut statement: oracledb::Statement,
                           binds: &Binds,
                           matched: Matched| {
                let is_plsql = statement.is_plsql();
                let (query, result) = {
                    // A block names each placeholder once: its values go in
                    // their order, with none of the crate's name matching.
                    let positional = if is_plsql {
                        binds.in_order(&matched)
                    } else {
                        None
                    };
                    let named = if positional.is_none() {
                        binds.named(&matched, statement.bind_names())
                    } else {
                        Vec::new()
                    };
                    let params: Vec<_> = named.iter().map(|(n, v)| (n.as_str(), *v)).collect();
                    if let Some(values) = positional {
                        (None, Some(statement.execute(&values)?))
                    } else if statement.is_query() {
                        let cursor = match statement.query_named(&params) {
                            // The prefetched rows hold a value of a type the
                            // crate cannot read (XMLTYPE): the whole response
                            // was read, so the Session is fine. A column of a
                            // later type is described normally and only
                            // fetching it fails (spec #32 §6), so the query
                            // runs again without prefetch, which describes
                            // it; its first fetch then fails. One Round trip
                            // more, only on this path.
                            Err(e)
                                if matches!(
                                    e.kind(),
                                    oracledb::ErrorKind::UnsupportedDbType(_)
                                ) =>
                            {
                                build(session, false, true)?.query_named(&params)?
                            }
                            cursor => cursor?,
                        };
                        (Some(cursor), None)
                    } else {
                        (None, Some(statement.execute_named(&params)?))
                    }
                };
                // The warning of this execute only: the Session's last
                // warning (`last_warning()`) outlives it, across pooled
                // Connections.
                let warning = match (&query, &result) {
                    (Some(cursor), _) => cursor.warning(),
                    (_, Some(result)) => result.warning(),
                    _ => None,
                }
                .map(str::to_owned);
                Ok::<_, Error>((query, result, warning))
            };
            // What the execute gave back, read for PHP: it can still fail
            // after the execute's Round trip.
            let mut read = |binds: &mut Binds,
                            query: Option<oracledb::Cursor>,
                            mut result: Option<ExecResult>,
                            is_plsql: bool,
                            is_dml: bool| {
                // What the execute gave back may point at the temporary LOBs
                // its binds were written into (an OUT parameter set to the
                // IN one, a `select :c`): everything born of it keeps them.
                let options = &options.keeping(binds.take_written(&self.state));
                // Each Cursor becomes a PHP object at once: the engine frees
                // it even after a PHP fatal error skips these frames, which
                // would leak its `Arc` and keep the Session on loan.
                let new_cursor = |cursor| {
                    NativeCursor::new(Arc::clone(&self.state), cursor, options, Vec::new())
                        .map(ZendClassObject::new)
                };
                let (row_count, cursor, out_values) = match query {
                    Some(cursor) => {
                        let cursor = new_cursor(cursor)?;
                        (
                            0,
                            Some(cursor),
                            binds.out_values(None, false, &self.state, options)?,
                        )
                    }
                    None => {
                        // The server counts 1 for a PL/SQL block; only DML
                        // counts.
                        let count = match &result {
                            Some(result) if is_dml => result.rows_affected(),
                            _ => 0,
                        };
                        let out_values =
                            binds.out_values(result.as_mut(), is_plsql, &self.state, options)?;
                        (count, None, out_values)
                    }
                };
                // Each DBMS_SQL.RETURN_RESULT, in production order,
                // described in this Round trip; rows come on first fetch.
                // Registered like any Cursor, so Release drops them.
                if let Some(result) = result.as_mut() {
                    for result in result.implicit_results() {
                        implicit.push(new_cursor(result)?);
                    }
                }
                Ok::<_, Error>((row_count, cursor, out_values))
            };
            let (row_count, cursor, warning, out_values) =
                self.state.timed(options.timeout, || {
                    // Building parses the SQL on the client: no Round trip.
                    let mut statement = self.state.with(|session| prepare(session, true))?;
                    if query_only && !statement.is_query() {
                        return Err(Error::usage(
                            "select() runs a query, and this statement is not one; run it with run().",
                        ));
                    }
                    let (is_plsql, is_dml) = (statement.is_plsql(), statement.is_dml());
                    // A block (its Implicit results) and OUT values are read
                    // after the execute, and reading them can fail: under
                    // Autocommit such a statement runs without the commit,
                    // which follows once they were read (one Round trip
                    // more), so a failed call never commits.
                    let commit_after =
                        options.autocommit && !statement.is_query() && (is_plsql || binds.has_out());
                    if commit_after {
                        drop(statement);
                        statement = self.state.with(|session| prepare(session, false))?;
                    }
                    // Every check that needs no Round trip, before the LOB
                    // writes, which do.
                    let matched = binds.matched(statement.bind_names())?;
                    binds.write_lobs(&self.state)?;
                    // Read outside the Session's lock: reading builds PHP
                    // values (see `lock()`).
                    let outcome = self
                        .state
                        .with(|session| execute(session, statement, &binds, matched))
                        .and_then(|(query, result, warning)| {
                            let (row_count, cursor, out_values) =
                                read(&mut binds, query, result, is_plsql, is_dml)?;
                            Ok((row_count, cursor, warning, out_values))
                        });
                    if !commit_after {
                        return outcome;
                    }
                    // The crate may fail decoding a response whose statement
                    // ran (an OSON id it cannot read): from the execute on, a
                    // failure rolls back.
                    outcome
                        .and_then(|values| {
                            self.state.with(|session| Ok(session.commit()?))?;
                            Ok(values)
                        })
                        .map_err(|e| undo(&self.state, e))
                })?;

            let mut result = ZendHashTable::with_capacity(5);
            let put = |e: ext_php_rs::error::Error| Error::unsupported(e.to_string());
            result
                .insert("rowCount", i64::try_from(row_count).unwrap_or(i64::MAX))
                .map_err(put)?;
            match cursor {
                Some(cursor) => result.insert("cursor", cursor).map_err(put)?,
                None => result.insert("cursor", ()).map_err(put)?,
            }
            result.insert("outValues", out_values).map_err(put)?;
            let mut results = ZendHashTable::new();
            for cursor in implicit {
                results.push(cursor).map_err(put)?;
            }
            result.insert("implicitResults", results).map_err(put)?;
            result.insert("warning", warning.as_deref()).map_err(put)?;
            Ok(result)
        })
    }
}
