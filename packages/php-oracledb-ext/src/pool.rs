//! Where Sessions come from (spec #32 §11): one Pool per process per Pool
//! key, held in a `static` registry, or a new Session per `connect()` for a
//! Standalone Connection.
//!
//! - A Pool is created lazily, on the first `connect()` for its key, never in
//!   MINIT: FPM forks its workers after MINIT.
//! - Every lookup checks the PID. A forked child never touches the Pool it
//!   inherited (its manager thread does not exist in the child, and its
//!   sockets belong to the parent): it forgets it and creates its own. A
//!   Lease the child inherited ends no loan either (see [`Lease`]).
//! - A Pool with no Session on loan, and no `connect()` or end of a loan
//!   for `oracledb.pool_idle_timeout` seconds, is closed by a later
//!   `connect()`, which never waits for it: its manager thread logs off its
//!   Sessions.
//! - MSHUTDOWN closes every Pool of this process and joins its manager
//!   thread, evicted Pools' included, so no thread runs code of an unloaded
//!   library (FrankenPHP reloads the module in the same process). The Pools
//!   close side by side, each within its `connectTimeout`. A Pool that
//!   fails to close, or is still closing a moment after that, is logged and
//!   leaked.
//! - The crate's `acquire()` waits forever at the ceiling (C13), so a timed
//!   counting gate with `maxConnections` permits sits in front of it.
//! - `min` and `increment` are 1 (C12); a Session idle for `pingInterval`
//!   or more is pinged on acquire and dropped if the ping fails.

use std::collections::HashMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Condvar, LazyLock, Mutex, MutexGuard, Weak};
use std::time::{Duration, Instant};

use crate::connect;
use crate::error::{Error, Kind};

/// Run on every new Session, before its first use: ORA-00001 would
/// otherwise carry an ORA-03301 line with the row's values (spec #32,
/// amendment to §11 / §12). A pooled Session runs it through the crate's
/// session callback, on its first loan.
const SESSION_SETUP: &str = "alter session set error_message_details = off";

/// The Pool key: exactly the fields of `$pool` (spec #32 §3). Durations are
/// in milliseconds. `connect()` reads it borrowing the strings of `$pool`
/// (`PoolKey<&str>`); the registry keeps owned ones.
#[derive(Clone, PartialEq, Eq, Hash)]
pub struct PoolKey<S = String> {
    pub dsn: S,
    pub user: S,
    pub password: S,
    pub proxy_user: Option<S>,
    pub wallet_location: Option<S>,
    pub wallet_password: Option<S>,
    pub config_dir: Option<S>,
    pub connect_timeout: i64,
    pub drcp_connection_class: Option<S>,
    pub max_connections: i64,
    pub acquire_timeout: i64,
    pub ping_interval: i64,
    pub statement_cache_size: i64,
    pub standalone: bool,
    /// PHP's default time zone when the Pool was created
    /// (`date_default_timezone_get()`), by name: every Session of the Pool
    /// gets it as its Session time zone at logon (C20). Not in `$pool`: the
    /// Extension reads it itself. A later `date_default_timezone_set()`
    /// makes the next `connect()` use another Pool.
    pub time_zone: S,
}

impl PoolKey<&str> {
    fn owned(&self) -> PoolKey {
        let owned = |value: Option<&str>| value.map(str::to_string);
        PoolKey {
            dsn: self.dsn.to_string(),
            user: self.user.to_string(),
            password: self.password.to_string(),
            proxy_user: owned(self.proxy_user),
            wallet_location: owned(self.wallet_location),
            wallet_password: owned(self.wallet_password),
            config_dir: owned(self.config_dir),
            connect_timeout: self.connect_timeout,
            drcp_connection_class: owned(self.drcp_connection_class),
            max_connections: self.max_connections,
            acquire_timeout: self.acquire_timeout,
            ping_interval: self.ping_interval,
            statement_cache_size: self.statement_cache_size,
            standalone: self.standalone,
            time_zone: self.time_zone.to_string(),
        }
    }

    fn is(&self, key: &PoolKey) -> bool {
        let same = |a: Option<&str>, b: &Option<String>| a == b.as_deref();
        self.dsn == key.dsn
            && self.user == key.user
            && self.password == key.password
            && same(self.proxy_user, &key.proxy_user)
            && same(self.wallet_location, &key.wallet_location)
            && same(self.wallet_password, &key.wallet_password)
            && same(self.config_dir, &key.config_dir)
            && self.connect_timeout == key.connect_timeout
            && same(self.drcp_connection_class, &key.drcp_connection_class)
            && self.max_connections == key.max_connections
            && self.acquire_timeout == key.acquire_timeout
            && self.ping_interval == key.ping_interval
            && self.statement_cache_size == key.statement_cache_size
            && self.standalone == key.standalone
            && self.time_zone == key.time_zone
    }
}

impl PoolKey {
    #[cfg(test)]
    fn view(&self) -> PoolKey<&str> {
        PoolKey {
            dsn: &self.dsn,
            user: &self.user,
            password: &self.password,
            proxy_user: self.proxy_user.as_deref(),
            wallet_location: self.wallet_location.as_deref(),
            wallet_password: self.wallet_password.as_deref(),
            config_dir: self.config_dir.as_deref(),
            connect_timeout: self.connect_timeout,
            drcp_connection_class: self.drcp_connection_class.as_deref(),
            max_connections: self.max_connections,
            acquire_timeout: self.acquire_timeout,
            ping_interval: self.ping_interval,
            statement_cache_size: self.statement_cache_size,
            standalone: self.standalone,
            time_zone: &self.time_zone,
        }
    }

    fn max_connections(&self) -> Result<usize, Error> {
        usize::try_from(self.max_connections)
            .ok()
            .filter(|n| *n >= 1)
            .ok_or_else(|| Error::new(Kind::Configuration, "'maxConnections' must be at least 1."))
    }

    fn acquire_timeout(&self) -> Result<Duration, Error> {
        u64::try_from(self.acquire_timeout)
            .map(Duration::from_millis)
            .map_err(|_| {
                Error::new(
                    Kind::Configuration,
                    "'acquireTimeout' must not be negative.",
                )
            })
    }

    fn ping_interval(&self) -> Result<Duration, Error> {
        u64::try_from(self.ping_interval)
            .map(Duration::from_millis)
            .map_err(|_| Error::new(Kind::Configuration, "'pingInterval' must not be negative."))
    }

    fn statement_cache_size(&self) -> Result<usize, Error> {
        usize::try_from(self.statement_cache_size).map_err(|_| {
            Error::new(
                Kind::Configuration,
                "'statementCacheSize' must not be negative.",
            )
        })
    }

    /// Fails before any network I/O if the `dsn` or the wallet is one the
    /// crate would mishandle (spec #32 §11, "Connect parameters").
    fn check(&self) -> Result<Option<String>, Error> {
        let config_dir = connect::config_dir(self.config_dir.as_deref());
        connect::check_dsn(&self.dsn, config_dir.as_deref())?;
        if let Some(wallet) = &self.wallet_location {
            connect::check_wallet(wallet)?;
        }
        Ok(config_dir)
    }

    fn user(&self) -> String {
        connect::user(&self.user, self.proxy_user.as_deref())
    }

    fn connection_class(&self) -> String {
        connect::connection_class(self.drcp_connection_class.as_deref(), &self.user)
    }

    fn connect_timeout(&self) -> Result<Option<Duration>, Error> {
        connect::connect_timeout(self.connect_timeout).map(Some)
    }

    fn config(&self) -> Result<oracledb::Config, Error> {
        let config_dir = self.check()?;
        let mut config = oracledb::Config::default()
            .set_credentials(&self.user(), &self.password)
            .set_stmtcachesize(self.statement_cache_size()?)
            .set_time_zone(&self.time_zone)
            .set_cclass(self.connection_class())
            .set_transport_connect_timeout(self.connect_timeout()?);
        if let Some(dir) = &config_dir {
            config = config.set_config_dir(dir);
        }
        if let Some(wallet) = &self.wallet_location {
            config = config.set_wallet_location(wallet);
        }
        if let Some(password) = &self.wallet_password {
            config = config.set_wallet_password(password);
        }
        config.set_connect_string(&self.dsn).map_err(Error::connect)
    }

    fn pool_config(&self) -> Result<oracledb::PoolConfig, Error> {
        let config_dir = self.check()?;
        let mut config = oracledb::PoolConfig::default()
            .set_credentials(&self.user(), &self.password)
            .set_stmtcachesize(self.statement_cache_size()?)
            .set_min_connections(1)
            .set_connection_increment(1)
            .set_max_connections(self.max_connections()?)
            .set_ping_interval(Some(self.ping_interval()?))
            .set_time_zone(&self.time_zone)
            .set_cclass(self.connection_class())
            .set_transport_connect_timeout(self.connect_timeout()?)
            .set_session_callback(|session| session.execute(SESSION_SETUP, &[]).map(drop));
        if let Some(dir) = &config_dir {
            config = config.set_config_dir(dir);
        }
        if let Some(wallet) = &self.wallet_location {
            config = config.set_wallet_location(wallet);
        }
        if let Some(password) = &self.wallet_password {
            config = config.set_wallet_password(password);
        }
        config.set_connect_string(&self.dsn).map_err(Error::connect)
    }

    /// A crate error while opening a Session: a logon that ran out of
    /// `connectTimeout` is ORA-12170.
    fn connect_error(&self, e: oracledb::Error) -> Error {
        match e.kind() {
            oracledb::ErrorKind::CallTimeoutExceeded => {
                Error::connect_timeout(self.connect_timeout)
            }
            _ => Error::connect(e),
        }
    }
}

impl std::fmt::Debug for PoolKey {
    /// Never shows the secrets.
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PoolKey")
            .field("dsn", &self.dsn)
            .field("user", &self.user)
            .field("standalone", &self.standalone)
            .field("time_zone", &self.time_zone)
            .finish_non_exhaustive()
    }
}

/// A Session on loan to one Connection. Dropping it ends the loan: a pooled
/// Session goes back to its Pool (then its permit frees), a standalone one
/// logs off.
///
/// A forked child holds copies of its parent's Leases, whose Sessions run
/// over the parent's sockets. Only the process that acquired a Session ends
/// its loan: in any other, a Lease is leaked, with nothing sent to the
/// server, and so is its permit, which may hold the last reference to the
/// parent's Pool.
pub struct Lease {
    // Ended in Drop, before `permit` frees.
    session: Option<oracledb::Connection>,
    permit: Option<Permit>,
    notes: Arc<TypeNotes>,
    /// The process that acquired the Session.
    pid: u32,
}

/// What the Extension learns about the database's types while using a
/// Session, shared by every Session of its Pool (spec #32 §7: described on
/// first use, cached per Pool, never invalidated). A Standalone Connection
/// has its own.
#[derive(Default)]
pub struct TypeNotes {
    /// Packaged Collection types already checked, by canonical name:
    /// whether each is indexed by strings (`INDEX BY VARCHAR2`), which the
    /// crate cannot tell from a nested table.
    pub string_indexed: Mutex<HashMap<String, bool>>,
}

impl Lease {
    fn new(session: oracledb::Connection, permit: Option<Permit>, notes: Arc<TypeNotes>) -> Self {
        Self {
            session: Some(session),
            permit,
            notes,
            pid: std::process::id(),
        }
    }

    /// Whether another process acquired the Session: a forked child's copy
    /// of its parent's Lease.
    pub fn is_inherited(&self) -> bool {
        self.pid != std::process::id()
    }

    pub fn notes(&self) -> &TypeNotes {
        &self.notes
    }

    pub fn session(&self) -> &oracledb::Connection {
        // Only Drop and discard() take it.
        self.session
            .as_ref()
            .expect("a Lease holds its Session until dropped")
    }

    /// Ends the loan of a Session that must never be used again (Broken).
    ///
    /// A standalone Session logs off (or is simply gone). A pooled one is
    /// dropped from the crate's Pool, never returned, even when its
    /// transport is still open (a panic, ORA-00028 from a kill without
    /// `immediate`, ORA-00600): the Pool's manager logs it off and the Pool
    /// can open another one in its place. The permit then frees as usual.
    /// An inherited Lease is leaked, as in Drop.
    pub fn discard(mut self) {
        if self.is_inherited() {
            return;
        }
        if let Some(mut session) = self.session.take() {
            let _ = session.close_and_drop();
        }
    }
}

impl Drop for Lease {
    fn drop(&mut self) {
        if self.is_inherited() {
            std::mem::forget(self.session.take());
            std::mem::forget(self.permit.take());
            return;
        }
        if let Some(mut session) = self.session.take() {
            // A Session that fails to go back or log off is gone either way.
            let _ = session.close();
        }
        self.permit.take();
    }
}

/// Gets a Session for `key`: from the process's Pool for it, or a new
/// standalone one.
pub fn acquire(key: &PoolKey<&str>) -> Result<Lease, Error> {
    if key.standalone {
        return connect_standalone(&key.owned());
    }
    REGISTRY.pool(key)?.acquire()
}

/// Closes every Pool of this process (MSHUTDOWN).
pub fn shutdown() {
    REGISTRY.shutdown(&mut log);
}

fn connect_standalone(key: &PoolKey) -> Result<Lease, Error> {
    let session = oracledb::connect(key.config()?).map_err(|e| key.connect_error(e))?;
    session
        .execute(SESSION_SETUP, &[])
        .map_err(Error::connect)?;
    Ok(Lease::new(session, None, Arc::default()))
}

/// One Pool of the registry, with the gate in front of it.
pub struct SharedPool {
    pool: oracledb::Pool,
    gate: Gate,
    max_connections: usize,
    acquire_timeout: Duration,
    /// `connectTimeout`, in ms, for the error when it runs out.
    connect_timeout: i64,
    notes: Arc<TypeNotes>,
    /// When a `connect()` or the end of a loan last used it, on `clock()`.
    last_used: AtomicU64,
}

impl SharedPool {
    fn create(key: &PoolKey) -> Result<Self, Error> {
        let max_connections = key.max_connections()?;
        let acquire_timeout = key.acquire_timeout()?;
        let pool = oracledb::create_pool(key.pool_config()?).map_err(|e| key.connect_error(e))?;
        Ok(Self {
            pool,
            gate: Gate::new(max_connections),
            max_connections,
            acquire_timeout,
            connect_timeout: key.connect_timeout,
            notes: Arc::default(),
            last_used: AtomicU64::new(0),
        })
    }

    fn touch(&self, now: u64) {
        self.last_used.store(now, Ordering::Relaxed);
    }

    /// Whether nobody holds it but the registry and nobody used it for
    /// `timeout`, both in milliseconds on `clock()`.
    fn is_idle(self: &Arc<Self>, now: u64, timeout: u64) -> bool {
        Arc::strong_count(self) == 1
            && now.saturating_sub(self.last_used.load(Ordering::Relaxed)) >= timeout
    }

    fn acquire(self: &Arc<Self>) -> Result<Lease, Error> {
        let permit = self.enter()?;
        let session = self.pool.acquire().map_err(|e| match e.kind() {
            oracledb::ErrorKind::CallTimeoutExceeded => {
                Error::connect_timeout(self.connect_timeout)
            }
            _ => Error::connect(e),
        })?;
        Ok(Lease::new(session, Some(permit), Arc::clone(&self.notes)))
    }

    /// Waits up to `acquireTimeout` for one of the `maxConnections` permits.
    fn enter(self: &Arc<Self>) -> Result<Permit, Error> {
        let deadline = Instant::now() + self.acquire_timeout;
        let mut free = lock(&self.gate.free);
        while *free == 0 {
            let left = deadline.saturating_duration_since(Instant::now());
            if left.is_zero() {
                return Err(Error::new(
                    Kind::PoolExhausted,
                    format!(
                        "No Session of the Pool became free within the acquireTimeout of {} ms; all {} (maxConnections) are in use.",
                        self.acquire_timeout.as_millis(),
                        self.max_connections,
                    ),
                ));
            }
            free = self
                .gate
                .freed
                .wait_timeout(free, left)
                .unwrap_or_else(|poisoned| poisoned.into_inner())
                .0;
        }
        *free -= 1;
        Ok(Permit {
            pool: Arc::clone(self),
        })
    }
}

/// A counting gate: `free` permits left, `freed` signalled on each return.
struct Gate {
    free: Mutex<usize>,
    freed: Condvar,
}

impl Gate {
    fn new(permits: usize) -> Self {
        Self {
            free: Mutex::new(permits),
            freed: Condvar::new(),
        }
    }
}

/// The right to hold one Session of a Pool, returned on drop.
struct Permit {
    pool: Arc<SharedPool>,
}

impl Drop for Permit {
    fn drop(&mut self) {
        // A Connection held past the idle timeout leaves its Pool open for
        // another one.
        self.pool.touch(clock());
        *lock(&self.pool.gate.free) += 1;
        self.pool.gate.freed.notify_one();
    }
}

/// A lock that a panic elsewhere does not make unusable.
///
/// No PHP code may run while the guard lives: not user code, and not the
/// building of a PHP array, object or string, which can hit `memory_limit`.
/// A PHP fatal error jumps over the Rust frames without dropping them, so
/// the lock stays held, and the next call that takes it on this thread
/// hangs the worker (#102).
pub fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner())
}

const IDLE_CHECK_INTERVAL: Duration = Duration::from_secs(60);

/// The process's Pools. Created on the first `connect()`, after MINIT
/// registered `oracledb.pool_idle_timeout`.
static REGISTRY: LazyLock<Registry> = LazyLock::new(|| {
    Registry::new(
        Duration::from_secs(crate::ini::pool_idle_timeout()),
        IDLE_CHECK_INTERVAL,
        log,
    )
});

struct Entry {
    pool: Arc<SharedPool>,
    /// The process that created the Pool.
    pid: u32,
}

/// Pools by key, each tagged with the PID of the process that created it.
///
/// A Pool with no Session on loan, and no `connect()` or end of a loan for
/// `idle_timeout`, is closed (spec #32 §3). `connect()` looks for such
/// Pools at most once per `check_interval`, on its own thread: the registry
/// runs no thread of its own, which MSHUTDOWN would have to stop and a fork
/// would lose.
pub struct Registry {
    entries: Mutex<HashMap<PoolKey, Entry>>,
    /// The Pool of the last lookup, so the next one for the same key (the
    /// usual case: every `connect()` of an application) neither copies nor
    /// hashes the key.
    last: Mutex<Option<Last>>,
    /// Zero keeps every Pool until MSHUTDOWN.
    idle_timeout: Duration,
    check_interval: Duration,
    /// When the next check is due, on `clock()`.
    next_check: AtomicU64,
    /// The background closes of evicted Pools, which MSHUTDOWN waits for.
    closing: Mutex<Vec<Closing>>,
    log: fn(String),
}

/// A Pool closing in the background.
struct Closing {
    handle: oracledb::PoolCloseHandle,
    /// The process that started the close: only it has the thread.
    pid: u32,
    connect_timeout: Duration,
    /// `user@dsn`, for the log.
    name: String,
}

/// The Pool of the registry's last lookup. Weak: only `entries` keeps a
/// Pool, so MSHUTDOWN can close it. The PID sends a forked child to
/// `entries`, which replaces the Pool it inherited.
struct Last {
    key: PoolKey,
    pool: Weak<SharedPool>,
    pid: u32,
}

impl Registry {
    /// A registry that closes a Pool idle for `idle_timeout` (never with
    /// zero), looking at most once per `check_interval`, and reports a Pool
    /// it cannot close to `log`.
    pub fn new(idle_timeout: Duration, check_interval: Duration, log: fn(String)) -> Self {
        Self {
            entries: Mutex::default(),
            last: Mutex::default(),
            idle_timeout,
            check_interval,
            next_check: AtomicU64::new(clock().saturating_add(millis(check_interval))),
            closing: Mutex::default(),
            log,
        }
    }

    /// The Pool for `key`, created on first use; an inherited one (another
    /// PID) is forgotten, never closed, and replaced. Closes the idle Pools
    /// when a check is due.
    pub fn pool(&self, key: &PoolKey<&str>) -> Result<Arc<SharedPool>, Error> {
        let pool = self.find(key)?;
        let now = clock();
        pool.touch(now);
        self.evict_if_due(now);
        Ok(pool)
    }

    fn find(&self, key: &PoolKey<&str>) -> Result<Arc<SharedPool>, Error> {
        let pid = std::process::id();
        let last = lock(&self.last)
            .as_ref()
            .filter(|last| last.pid == pid && key.is(&last.key))
            .and_then(|last| last.pool.upgrade());
        if let Some(pool) = last {
            return Ok(pool);
        }
        let key = key.owned();
        let pool = self.entry(&key, pid)?;
        *lock(&self.last) = Some(Last {
            key,
            pool: Arc::downgrade(&pool),
            pid,
        });
        Ok(pool)
    }

    /// Closes the idle Pools if no check ran for `check_interval`. Only one
    /// thread runs a due check; the others go on.
    fn evict_if_due(&self, now: u64) {
        if self.idle_timeout.is_zero() {
            return;
        }
        let due = self.next_check.load(Ordering::Relaxed);
        if now < due
            || self
                .next_check
                .compare_exchange(
                    due,
                    now.saturating_add(millis(self.check_interval)),
                    Ordering::Relaxed,
                    Ordering::Relaxed,
                )
                .is_err()
        {
            return;
        }
        let evicted = self.take_idle(now);
        if evicted.is_empty() {
            return;
        }
        let mut log = self.log;
        let started: Vec<_> = evicted
            .into_iter()
            .filter_map(|(key, pool)| close(&key, pool, &mut log))
            .collect();
        let pid = std::process::id();
        let mut closing = lock(&self.closing);
        // An inherited handle is never dropped: its thread is the parent's.
        closing.retain(|closing| closing.pid != pid || !closing.handle.is_finished());
        closing.extend(started);
    }

    /// Removes from the registry every Pool of this process that nobody
    /// holds and nobody used (a `connect()`, the end of a loan) for
    /// `idle_timeout`.
    ///
    /// Both locks are held, so no `connect()` can take one of them in the
    /// meantime: each is held by its `Arc` alone and closes.
    fn take_idle(&self, now: u64) -> Vec<(PoolKey, Arc<SharedPool>)> {
        let pid = std::process::id();
        let idle_timeout = millis(self.idle_timeout);
        let mut entries = lock(&self.entries);
        let mut last = lock(&self.last);
        let evicted: Vec<_> = entries
            .extract_if(|_, entry| entry.pid == pid && entry.pool.is_idle(now, idle_timeout))
            .map(|(key, entry)| (key, entry.pool))
            .collect();
        if last.as_ref().is_some_and(|last| {
            evicted
                .iter()
                .any(|(_, pool)| Weak::as_ptr(&last.pool) == Arc::as_ptr(pool))
        }) {
            *last = None;
        }
        evicted
    }

    fn entry(&self, key: &PoolKey, pid: u32) -> Result<Arc<SharedPool>, Error> {
        let mut entries = lock(&self.entries);
        if let Some(entry) = entries.get(key) {
            if entry.pid == pid {
                return Ok(Arc::clone(&entry.pool));
            }
            if let Some(inherited) = entries.remove(key) {
                std::mem::forget(inherited);
            }
        }
        let pool = Arc::new(SharedPool::create(key)?);
        entries.insert(
            key.clone(),
            Entry {
                pool: Arc::clone(&pool),
                pid,
            },
        );
        Ok(pool)
    }

    /// Starts closing every Pool this process created, then joins every
    /// manager thread, evicted Pools' included, and forgets inherited ones.
    /// The Pools close side by side, so this takes about one
    /// `connectTimeout` even on a database that stopped answering. A Pool
    /// that cannot close (a Session still out), or that has not closed
    /// after the largest `connectTimeout` and a margin, is reported to `log`
    /// and leaked.
    pub fn shutdown(&self, log: &mut dyn FnMut(String)) {
        lock(&self.last).take();
        let entries = std::mem::take(&mut *lock(&self.entries));
        let mut closing: Vec<Closing> = forget_inherited(entries, |(_, entry)| entry.pid)
            .filter_map(|(key, entry)| close(&key, entry.pool, log))
            .collect();
        let evicted = std::mem::take(&mut *lock(&self.closing));
        closing.extend(forget_inherited(evicted, |closing| closing.pid));
        // The manager thread may be logging off a Session the crate dropped
        // before the close, which no timeout bounds.
        let deadline = Instant::now()
            + closing
                .iter()
                .map(|closing| closing.connect_timeout)
                .max()
                .unwrap_or_default()
            + SHUTDOWN_MARGIN;
        while Instant::now() < deadline && closing.iter().any(|c| !c.handle.is_finished()) {
            std::thread::sleep(Duration::from_millis(10));
        }
        for closing in closing {
            if closing.handle.is_finished() {
                closing.handle.join();
            } else {
                log(leaking(&closing.name, "it did not finish closing in time"));
                std::mem::forget(closing);
            }
        }
    }
}

/// The items this process created. The others are forgotten, never
/// dropped: their threads and sockets are the parent's.
fn forget_inherited<T>(
    items: impl IntoIterator<Item = T>,
    pid: fn(&T) -> u32,
) -> impl Iterator<Item = T> {
    let current = std::process::id();
    items.into_iter().filter_map(move |item| {
        if pid(&item) == current {
            Some(item)
        } else {
            std::mem::forget(item);
            None
        }
    })
}

/// How long MSHUTDOWN waits for the Pools to close beyond their largest
/// `connectTimeout`.
const SHUTDOWN_MARGIN: Duration = Duration::from_secs(1);

/// Starts closing a Pool without waiting for it: its manager thread logs
/// off its Sessions within the Pool's `connectTimeout` and ends. A Pool
/// that cannot close (a Session still out) is reported to `log` and leaked.
fn close(key: &PoolKey, pool: Arc<SharedPool>, log: &mut dyn FnMut(String)) -> Option<Closing> {
    let name = format!("{}@{}", key.user, key.dsn);
    let mut shared = match Arc::try_unwrap(pool) {
        Ok(shared) => shared,
        Err(in_use) => {
            log(leaking(&name, "a Session is still in use"));
            std::mem::forget(in_use);
            return None;
        }
    };
    let connect_timeout = Duration::from_millis(shared.connect_timeout.unsigned_abs());
    match shared.pool.close_in_background(connect_timeout) {
        Ok(handle) => Some(Closing {
            handle,
            pid: std::process::id(),
            connect_timeout,
            name,
        }),
        Err(e) => {
            log(leaking(&name, e));
            std::mem::forget(shared);
            None
        }
    }
}

fn leaking(name: &str, reason: impl std::fmt::Display) -> String {
    format!("oracledb: could not close the Pool for {name}, leaking it: {reason}")
}

/// The clock of the idle checks: milliseconds since its first reading.
fn clock() -> u64 {
    static EPOCH: LazyLock<Instant> = LazyLock::new(Instant::now);
    millis(EPOCH.elapsed())
}

/// `duration` in whole milliseconds, the unit of `clock()`.
fn millis(duration: Duration) -> u64 {
    u64::try_from(duration.as_millis()).unwrap_or(u64::MAX)
}

/// Writes to PHP's error log (the `error_log` INI setting, else the SAPI's
/// log), never as a PHP warning.
fn log(message: String) {
    unsafe extern "C" {
        fn php_log_err_with_severity(message: *const std::ffi::c_char, severity: i32);
    }
    // syslog's LOG_NOTICE.
    const LOG_NOTICE: i32 = 5;
    if let Ok(message) = std::ffi::CString::new(message) {
        // SAFETY: a NUL-terminated string that outlives the call; PHP's log
        // is usable during MSHUTDOWN.
        unsafe { php_log_err_with_severity(message.as_ptr(), LOG_NOTICE) };
    }
}

#[cfg(test)]
mod tests {
    //! What a real database cannot provoke from PHP: a fork, several threads
    //! of one process, and MSHUTDOWN. They need the database of the Core
    //! suite, with the same variables and defaults as its phpunit.xml.dist:
    //! ORACLE_CONNECT_STRING, ORACLE_ADMIN_USER and ORACLE_ADMIN_PASSWORD.

    use std::collections::HashSet;
    use std::io::{Read, Write};
    use std::net::{Shutdown, SocketAddr, TcpListener, TcpStream, ToSocketAddrs};
    use std::sync::atomic::{AtomicBool, AtomicI64, Ordering};
    use std::sync::{Arc, Barrier, Mutex, MutexGuard};
    use std::thread;
    use std::time::{Duration, Instant};

    use super::{Lease, PoolKey, Registry, SharedPool, connect_standalone, lock};
    use crate::connection::ConnState;
    use crate::error::Kind;

    /// A key of its own per call, so no two tests share a Pool.
    fn key() -> PoolKey {
        static NEXT: AtomicI64 = AtomicI64::new(1);
        let env = |name, default: &str| std::env::var(name).unwrap_or_else(|_| default.to_string());
        PoolKey {
            dsn: env("ORACLE_CONNECT_STRING", "localhost:1521/FREEPDB1"),
            user: env("ORACLE_ADMIN_USER", "system"),
            password: env("ORACLE_ADMIN_PASSWORD", "oracle"),
            proxy_user: None,
            wallet_location: None,
            wallet_password: None,
            config_dir: None,
            connect_timeout: 20_000 + NEXT.fetch_add(1, Ordering::Relaxed),
            drcp_connection_class: None,
            max_connections: 4,
            acquire_timeout: 5_000,
            ping_interval: 60_000,
            statement_cache_size: 20,
            standalone: false,
            time_zone: "UTC".to_string(),
        }
    }

    const IDLE_TIMEOUT: Duration = Duration::from_secs(1);

    fn wait_past_the_idle_timeout() {
        thread::sleep(IDLE_TIMEOUT + Duration::from_millis(200));
    }

    /// A registry that closes a Pool idle for `idle_timeout` (none with
    /// zero), checking on every `connect()`.
    fn registry(idle_timeout: Duration) -> Registry {
        Registry::new(idle_timeout, Duration::ZERO, |message| {
            panic!("unexpected log: {message}")
        })
    }

    /// Runs MSHUTDOWN and returns what it logged.
    fn shut_down(registry: &Registry) -> Vec<String> {
        let mut logged = Vec::new();
        registry.shutdown(&mut |message| logged.push(message));
        logged
    }

    /// The Session behind a Lease: (SID, serial#).
    fn id(lease: &Lease) -> (usize, usize) {
        let session = lease.session();
        (session.session_id().unwrap(), session.serial_num().unwrap())
    }

    /// Whether the Session `(sid, serial)` is logged on, as `observer` sees
    /// it.
    fn logged_on(observer: &Lease, (sid, serial): (usize, usize)) -> bool {
        let count: i64 = observer
            .session()
            .query_row(
                "select count(*) from v$session where sid = :1 and serial# = :2",
                &[&(sid as i64), &(serial as i64)],
            )
            .unwrap()
            .get(0)
            .unwrap();
        count == 1
    }

    /// Whether the Session logs off within 5 s.
    fn logs_off(observer: &Lease, session: (usize, usize)) -> bool {
        let deadline = Instant::now() + Duration::from_secs(5);
        while logged_on(observer, session) {
            if Instant::now() >= deadline {
                return false;
            }
            thread::sleep(Duration::from_millis(50));
        }
        true
    }

    /// Runs the tests one at a time. A fork copies every lock as it is: a
    /// lock another test's thread holds at that moment (a lazy init in the
    /// crate, say) stays held forever in the child.
    fn one_at_a_time() -> MutexGuard<'static, ()> {
        static TESTS: Mutex<()> = Mutex::new(());
        TESTS
            .lock()
            .unwrap_or_else(|poisoned| poisoned.into_inner())
    }

    /// Runs `check` in a forked child and tells whether it returned true
    /// within 60 s. The child leaves with `_exit`, so it drops nothing it
    /// inherited unless `check` does.
    #[cfg(unix)]
    fn in_child(check: impl FnOnce() -> bool) -> bool {
        // SAFETY: the child runs only `check`, then `_exit`s.
        match unsafe { libc::fork() } {
            -1 => panic!("fork failed"),
            0 => {
                let passed =
                    std::panic::catch_unwind(std::panic::AssertUnwindSafe(check)).unwrap_or(false);
                // SAFETY: ends the child without running the parent's
                // destructors.
                unsafe { libc::_exit(if passed { 0 } else { 1 }) }
            }
            child => {
                let deadline = Instant::now() + Duration::from_secs(60);
                let mut status = 0;
                loop {
                    // SAFETY: polls the child just forked.
                    match unsafe { libc::waitpid(child, &mut status, libc::WNOHANG) } {
                        0 if Instant::now() < deadline => {
                            thread::sleep(Duration::from_millis(20));
                        }
                        0 => {
                            // SAFETY: kills and reaps the child just forked.
                            unsafe {
                                libc::kill(child, libc::SIGKILL);
                                libc::waitpid(child, &mut status, 0);
                            }
                            panic!("the forked child did not finish within 60 s");
                        }
                        pid => {
                            assert_eq!(pid, child);
                            return libc::WIFEXITED(status) && libc::WEXITSTATUS(status) == 0;
                        }
                    }
                }
            }
        }
    }

    #[cfg(target_os = "linux")]
    fn threads() -> usize {
        std::fs::read_dir("/proc/self/task").unwrap().count()
    }

    /// Whether this process comes to run `expected` threads within a
    /// second. A joined thread's /proc entry can outlive the join by a
    /// moment: join returns once the thread released its memory, before
    /// the kernel reaps its task.
    fn settles_at(expected: usize) -> bool {
        let deadline = Instant::now() + Duration::from_secs(1);
        loop {
            if threads() == expected {
                return true;
            }
            if Instant::now() >= deadline {
                return false;
            }
            thread::sleep(Duration::from_millis(5));
        }
    }

    /// Pool and lifecycle 14: the child forgets the Pool it inherited (never
    /// closes it, which would log off the parent's Sessions over shared
    /// sockets) and creates its own.
    #[test]
    #[cfg(unix)]
    fn a_forked_child_forgets_the_inherited_pool_and_creates_its_own() {
        let _one = one_at_a_time();
        let registry = registry(Duration::ZERO);
        let key = key();
        let inherited = registry.pool(&key.view()).unwrap();
        let parent_session = id(&inherited.acquire().unwrap());

        assert!(in_child(|| {
            let own = registry.pool(&key.view()).unwrap();
            let lease = own.acquire().unwrap();
            let fresh = !Arc::ptr_eq(&own, &inherited)
                && lease.session().ping().is_ok()
                && id(&lease) != parent_session;
            drop(lease);
            drop(own);
            // The child's MSHUTDOWN closes its own Pool only.
            let logged = shut_down(&registry);
            fresh && logged.is_empty()
        }));

        let lease = registry.pool(&key.view()).unwrap().acquire().unwrap();
        assert_eq!(id(&lease), parent_session);
        lease.session().ping().unwrap();
    }

    /// A forked child that frees the pooled Connection it inherited neither
    /// rolls back the parent's transaction nor returns its Session to the
    /// Pool, nor closes the Pool when that Connection holds its last
    /// reference.
    #[test]
    #[cfg(unix)]
    fn a_forked_child_freeing_an_inherited_pooled_connection_leaves_its_session_alone() {
        let _one = one_at_a_time();
        let mut pool = Some(Arc::new(SharedPool::create(&key()).unwrap()));
        let lease = pool.as_ref().unwrap().acquire().unwrap();

        assert_the_parent_keeps_its_session_when_a_child_frees_it(lease, || drop(pool.take()));
    }

    /// A forked child that frees the Standalone Connection it inherited
    /// neither rolls back the parent's transaction nor logs off its Session.
    #[test]
    #[cfg(unix)]
    fn a_forked_child_freeing_an_inherited_standalone_connection_leaves_its_session_alone() {
        let _one = one_at_a_time();
        let lease = connect_standalone(&key()).unwrap();

        assert_the_parent_keeps_its_session_when_a_child_frees_it(lease, || {});
    }

    /// A forked child cannot use the Connection it inherited: the call fails
    /// as `usage` before anything goes to the server, and the parent's
    /// Session works on.
    #[test]
    #[cfg(unix)]
    fn a_forked_child_cannot_use_an_inherited_connection() {
        let _one = one_at_a_time();
        let connection = ConnState::new(connect_standalone(&key()).unwrap(), None);

        assert!(in_child(|| {
            let ping = connection.with(|session| Ok(session.ping()?));
            ping.is_err_and(|e| e.kind() == Kind::Usage)
        }));

        connection.with(|session| Ok(session.ping()?)).unwrap();
    }

    /// The parent holds an uncommitted row and an open Cursor on `lease`,
    /// then forks. The child frees what `frees_first` frees, then its copies
    /// of the Cursor and the Connection, as PHP does when it ends. The
    /// parent still reads the whole Cursor, and another Session sees the row
    /// once the parent commits.
    #[cfg(unix)]
    fn assert_the_parent_keeps_its_session_when_a_child_frees_it(
        lease: Lease,
        frees_first: impl FnOnce(),
    ) {
        let other = connect_standalone(&key()).unwrap();
        other
            .session()
            .execute("drop table if exists fork_release", &[])
            .unwrap();
        other
            .session()
            .execute("create table fork_release (n number)", &[])
            .unwrap();
        let session = lease.session();
        session
            .execute("insert into fork_release values (1)", &[])
            .unwrap();
        let rows = session
            .statement("select level from dual connect by level <= 10")
            .unwrap()
            .fetch_array_size(2)
            .prefetch_rows(2)
            .build()
            .unwrap()
            .query(&[])
            .unwrap();
        let state = Arc::new(ConnState::new(lease, None));
        let mut cursor = Some(state.register(rows));
        let mut connection = Some(state);

        assert!(in_child(|| {
            frees_first();
            drop(cursor.take());
            drop(connection.take());
            true
        }));

        let cursor = cursor.unwrap();
        let read = lock(&cursor).as_mut().unwrap().map(Result::unwrap).count();
        assert_eq!(read, 10);
        let connection = connection.unwrap();
        connection.with(|session| Ok(session.commit()?)).unwrap();
        let committed: i64 = other
            .session()
            .query_row("select count(*) from fork_release", &[])
            .unwrap()
            .get(0)
            .unwrap();
        assert_eq!(committed, 1);
        other
            .session()
            .execute("drop table fork_release", &[])
            .unwrap();
    }

    /// Under ZTS every thread shares the process's Pool, and the Pool grows
    /// under concurrent load to one Session per thread.
    #[test]
    fn threads_share_one_pool_and_never_a_session() {
        let _one = one_at_a_time();
        const THREADS: usize = 4;
        let registry = registry(Duration::ZERO);
        let key = key();
        let all_held = Barrier::new(THREADS);

        let seen: Vec<(usize, (usize, usize))> = thread::scope(|scope| {
            let handles: Vec<_> = (0..THREADS)
                .map(|_| {
                    scope.spawn(|| {
                        let pool = registry.pool(&key.view()).unwrap();
                        let lease = pool.acquire().unwrap();
                        lease.session().ping().unwrap();
                        all_held.wait();
                        (Arc::as_ptr(&pool) as usize, id(&lease))
                    })
                })
                .collect();
            handles.into_iter().map(|h| h.join().unwrap()).collect()
        });

        let pools: HashSet<_> = seen.iter().map(|(pool, _)| pool).collect();
        let sessions: HashSet<_> = seen.iter().map(|(_, id)| id).collect();
        assert_eq!(pools.len(), 1, "one Pool");
        assert_eq!(sessions.len(), THREADS, "one Session per thread");
    }

    /// MSHUTDOWN joins every manager thread, so a FrankenPHP worker restart
    /// (MSHUTDOWN, unload, MINIT in the same process) leaves no thread
    /// running code of the unloaded library. Counted in a forked child,
    /// where no other test's threads run.
    #[test]
    #[cfg(target_os = "linux")]
    fn shutdown_closes_every_pool_and_joins_its_manager_thread() {
        let _one = one_at_a_time();
        assert!(in_child(|| {
            let registry = registry(Duration::ZERO);
            let before = threads();
            for _ in 0..2 {
                let lease = registry.pool(&key().view()).unwrap().acquire().unwrap();
                lease.session().ping().unwrap();
            }
            let with_pools = settles_at(before + 2);
            let logged = shut_down(&registry);
            with_pools && settles_at(before) && logged.is_empty()
        }));
    }

    /// MSHUTDOWN closes every Pool at once. With several Pools on a
    /// database that stopped answering, it takes about one `connectTimeout`,
    /// not one per Pool, and still leaves no Pool thread running.
    #[test]
    #[cfg(target_os = "linux")]
    fn shutdown_with_pools_on_a_silent_database_takes_about_one_connect_timeout() {
        let _one = one_at_a_time();
        const POOLS: usize = 3;
        const CONNECT_TIMEOUT: Duration = Duration::from_secs(1);
        let proxy = Proxy::start(&key().dsn);
        assert!(in_child(|| {
            let registry = registry(Duration::ZERO);
            let before = threads();
            for n in 0..POOLS {
                // A distinct connectTimeout, so a distinct Pool.
                let key = proxy.key(CONNECT_TIMEOUT + Duration::from_millis(n as u64));
                let lease = registry.pool(&key.view()).unwrap().acquire().unwrap();
                lease.session().ping().unwrap();
            }
            let with_pools = settles_at(before + POOLS);
            proxy.silence();
            let started = Instant::now();
            let logged = shut_down(&registry);
            with_pools
                && started.elapsed() < CONNECT_TIMEOUT * 2
                && settles_at(before)
                && logged.is_empty()
        }));
    }

    /// A TCP proxy to the database that can go silent: it then stops passing
    /// anything on, in either direction, while every connection stays open,
    /// so the database looks like a server that stopped answering. It runs
    /// in the test's process, so a forked child can use it, and the child
    /// tells it to go silent through a second port.
    struct Proxy {
        /// The `dsn` of the database through the proxy.
        dsn: String,
        silence: SocketAddr,
    }

    impl Proxy {
        fn start(dsn: &str) -> Self {
            let (address, service) = dsn
                .split_once('/')
                .expect("ORACLE_CONNECT_STRING is host:port/service_name");
            let database = address.to_socket_addrs().unwrap().next().unwrap();
            let silent = Arc::new(AtomicBool::new(false));

            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let dsn = format!("{}/{service}", listener.local_addr().unwrap());
            let forwarding = Arc::clone(&silent);
            thread::spawn(move || {
                for client in listener.incoming().flatten() {
                    let server = TcpStream::connect(database).unwrap();
                    pump(
                        client.try_clone().unwrap(),
                        server.try_clone().unwrap(),
                        &forwarding,
                    );
                    pump(server, client, &forwarding);
                }
            });

            let control = TcpListener::bind("127.0.0.1:0").unwrap();
            let silence = control.local_addr().unwrap();
            thread::spawn(move || {
                for mut request in control.incoming().flatten() {
                    silent.store(true, Ordering::SeqCst);
                    let _ = request.write_all(b"!");
                }
            });
            Self { dsn, silence }
        }

        /// A key through the proxy, with `connect_timeout`.
        fn key(&self, connect_timeout: Duration) -> PoolKey {
            PoolKey {
                dsn: self.dsn.clone(),
                connect_timeout: connect_timeout.as_millis() as i64,
                ..key()
            }
        }

        /// Returns once the proxy has gone silent.
        fn silence(&self) {
            let mut request = TcpStream::connect(self.silence).unwrap();
            request.read_exact(&mut [0]).unwrap();
        }
    }

    /// Passes on what `from` sends to `to` until either side closes,
    /// dropping it instead once the proxy has gone silent.
    fn pump(mut from: TcpStream, mut to: TcpStream, silent: &Arc<AtomicBool>) {
        let silent = Arc::clone(silent);
        thread::spawn(move || {
            let mut buf = [0u8; 8192];
            while let Ok(n @ 1..) = from.read(&mut buf) {
                if !silent.load(Ordering::SeqCst) && to.write_all(&buf[..n]).is_err() {
                    break;
                }
            }
            let _ = to.shutdown(Shutdown::Both);
        });
    }

    /// An idle Pool is closed by the next `connect()`, whatever its key,
    /// and a `connect()` with its key creates a new Pool.
    #[test]
    fn the_next_connect_closes_an_idle_pool_and_logs_off_its_sessions() {
        let _one = one_at_a_time();
        let registry = registry(IDLE_TIMEOUT);
        let (idle, busy) = (key(), key());
        let idle_session = id(&registry.pool(&idle.view()).unwrap().acquire().unwrap());

        wait_past_the_idle_timeout();
        let observer = registry.pool(&busy.view()).unwrap().acquire().unwrap();

        assert!(logs_off(&observer, idle_session));
        let lease = registry.pool(&idle.view()).unwrap().acquire().unwrap();
        assert_ne!(id(&lease), idle_session);
    }

    /// A Pool is never closed under a Connection still open, however long
    /// ago it connected.
    #[test]
    fn a_pool_with_a_session_on_loan_stays_open() {
        let _one = one_at_a_time();
        let registry = registry(IDLE_TIMEOUT);
        let (held, other) = (key(), key());
        let lease = registry.pool(&held.view()).unwrap().acquire().unwrap();
        let held_session = id(&lease);

        wait_past_the_idle_timeout();
        let observer = registry.pool(&other.view()).unwrap().acquire().unwrap();

        lease.session().ping().unwrap();
        drop(lease);
        assert!(logged_on(&observer, held_session));
        let again = registry.pool(&held.view()).unwrap().acquire().unwrap();
        assert_eq!(id(&again), held_session);
    }

    /// A Connection held longer than the idle timeout leaves its Pool open
    /// for another idle timeout after it ends.
    #[test]
    fn a_pool_stays_open_after_a_connection_held_past_the_idle_timeout() {
        let _one = one_at_a_time();
        let registry = registry(IDLE_TIMEOUT);
        let (held, other) = (key(), key());
        let lease = registry.pool(&held.view()).unwrap().acquire().unwrap();
        let held_session = id(&lease);
        wait_past_the_idle_timeout();
        drop(lease);

        registry.pool(&other.view()).unwrap();

        let again = registry.pool(&held.view()).unwrap().acquire().unwrap();
        assert_eq!(id(&again), held_session);
    }

    /// `oracledb.pool_idle_timeout = 0` keeps every Pool.
    #[test]
    fn an_idle_timeout_of_zero_closes_no_pool() {
        let _one = one_at_a_time();
        let registry = registry(Duration::ZERO);
        let (idle, other) = (key(), key());
        let idle_session = id(&registry.pool(&idle.view()).unwrap().acquire().unwrap());

        wait_past_the_idle_timeout();
        let observer = registry.pool(&other.view()).unwrap().acquire().unwrap();

        assert!(logged_on(&observer, idle_session));
        let again = registry.pool(&idle.view()).unwrap().acquire().unwrap();
        assert_eq!(id(&again), idle_session);
    }

    /// The `connect()` that closes an idle Pool never waits for its
    /// Sessions to log off, even when its database stopped answering.
    #[test]
    #[cfg(unix)]
    fn the_connect_that_closes_a_pool_on_a_silent_database_returns_at_once() {
        let _one = one_at_a_time();
        const CONNECT_TIMEOUT: Duration = Duration::from_secs(3);
        let proxy = Proxy::start(&key().dsn);
        assert!(in_child(|| {
            let registry = registry(IDLE_TIMEOUT);
            let silent = proxy.key(CONNECT_TIMEOUT);
            let other = key();
            registry.pool(&silent.view()).unwrap().acquire().unwrap();
            registry.pool(&other.view()).unwrap();
            proxy.silence();
            wait_past_the_idle_timeout();

            let started = Instant::now();
            registry.pool(&other.view()).unwrap();
            let returned_at_once = started.elapsed() < Duration::from_millis(100);
            // A Pool still open would lend its free Session without a logon.
            let closed = registry
                .pool(&silent.view())
                .and_then(|pool| pool.acquire())
                .is_err();
            let logged = shut_down(&registry);
            returned_at_once && closed && logged.is_empty()
        }));
    }

    /// A forked child never closes the Pool it inherited, however long it
    /// has been idle, so the parent's Sessions stay logged on.
    #[test]
    #[cfg(unix)]
    fn a_forked_child_never_evicts_the_pool_it_inherited() {
        let _one = one_at_a_time();
        let registry = registry(IDLE_TIMEOUT);
        let (inherited, other) = (key(), key());
        let parent_session = id(&registry.pool(&inherited.view()).unwrap().acquire().unwrap());

        assert!(in_child(|| {
            wait_past_the_idle_timeout();
            registry.pool(&other.view()).unwrap();
            shut_down(&registry).is_empty()
        }));

        let lease = registry.pool(&inherited.view()).unwrap().acquire().unwrap();
        assert_eq!(id(&lease), parent_session);
        lease.session().ping().unwrap();
    }

    /// MSHUTDOWN waits for the Pools that are still closing after an
    /// eviction, so a worker restart leaves no Pool thread running.
    #[test]
    #[cfg(target_os = "linux")]
    fn shutdown_joins_the_thread_of_an_evicted_pool_still_closing() {
        let _one = one_at_a_time();
        const CONNECT_TIMEOUT: Duration = Duration::from_secs(3);
        let proxy = Proxy::start(&key().dsn);
        assert!(in_child(|| {
            let registry = registry(IDLE_TIMEOUT);
            let before = threads();
            let silent = proxy.key(CONNECT_TIMEOUT);
            let other = key();
            registry.pool(&silent.view()).unwrap().acquire().unwrap();
            registry.pool(&other.view()).unwrap().acquire().unwrap();
            let with_pools = settles_at(before + 2);
            proxy.silence();
            wait_past_the_idle_timeout();
            registry.pool(&other.view()).unwrap();

            let logged = shut_down(&registry);
            with_pools && settles_at(before) && logged.is_empty()
        }));
    }

    /// A Pool whose manager thread is stuck logging off a discarded Session
    /// on a database that stopped answering is logged and leaked at
    /// MSHUTDOWN, which gives up on it after about its `connectTimeout`.
    #[test]
    #[cfg(target_os = "linux")]
    fn shutdown_leaks_a_pool_still_logging_off_a_discarded_session() {
        let _one = one_at_a_time();
        const CONNECT_TIMEOUT: Duration = Duration::from_secs(1);
        let proxy = Proxy::start(&key().dsn);
        assert!(in_child(|| {
            let registry = registry(Duration::ZERO);
            let before = threads();
            let silent = proxy.key(CONNECT_TIMEOUT);
            let lease = registry.pool(&silent.view()).unwrap().acquire().unwrap();
            lease.session().ping().unwrap();
            proxy.silence();
            lease.discard();

            let started = Instant::now();
            let logged = shut_down(&registry);
            started.elapsed() < CONNECT_TIMEOUT * 3
                && settles_at(before + 1)
                && logged.len() == 1
                && logged[0].contains("leaking it")
        }));
    }

    /// A Pool that cannot close at MSHUTDOWN (a Session still out) is logged
    /// and leaked, never waited for.
    #[test]
    #[cfg(target_os = "linux")]
    fn a_pool_that_cannot_close_is_logged_and_leaked() {
        let _one = one_at_a_time();
        assert!(in_child(|| {
            let registry = registry(Duration::ZERO);
            let before = threads();
            let lease = registry.pool(&key().view()).unwrap().acquire().unwrap();
            let logged = shut_down(&registry);
            let leaked = settles_at(before + 1);
            drop(lease);
            leaked && logged.len() == 1 && logged[0].contains("leaking it")
        }));
    }
}
