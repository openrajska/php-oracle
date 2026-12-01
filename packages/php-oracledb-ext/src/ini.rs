//! The Extension's INI settings. Each is process-wide and parsed once, at
//! MINIT, so only php.ini (or `-d`) can set it.

use std::ffi::{c_int, c_void};
use std::sync::atomic::{AtomicU64, Ordering};

use ext_php_rs::ffi::{E_WARNING, php_error_docref, zend_ini_entry, zend_long, zend_string};
use ext_php_rs::flags::IniEntryPermission;
use ext_php_rs::zend::{IniEntryDef, IniEntryDefs, ModuleEntry};

const SUCCESS: c_int = 0;
const FAILURE: c_int = -1;

static ENTRIES: IniEntryDefs<2> = IniEntryDefs::new([
    IniEntryDef {
        on_modify: Some(on_update_pool_idle_timeout),
        ..IniEntryDef::new(
            c"oracledb.pool_idle_timeout",
            c"600",
            IniEntryPermission::System,
        )
    },
    IniEntryDef::end(),
]);

static POOL_IDLE_TIMEOUT_SECONDS: AtomicU64 = AtomicU64::new(0);

unsafe extern "C" {
    fn zend_ini_parse_quantity_warn(
        value: *const zend_string,
        setting: *mut zend_string,
    ) -> zend_long;
    fn zend_unregister_ini_entries(module_number: i32);
    fn display_ini_entries(module: *mut ModuleEntry);
}

/// PHP's `OnUpdateLongGEZero`, which cannot be used as is: it writes through
/// `ZEND_INI_GET_ADDR`, whose base differs between ZTS and NTS builds. A
/// negative value fails, so PHP keeps the default.
unsafe extern "C" fn on_update_pool_idle_timeout(
    entry: *mut zend_ini_entry,
    new_value: *mut zend_string,
    _mh_arg1: *mut c_void,
    _mh_arg2: *mut c_void,
    _mh_arg3: *mut c_void,
    _stage: c_int,
) -> c_int {
    // SAFETY: the entry and value PHP passes to an INI modify handler.
    let seconds = unsafe { zend_ini_parse_quantity_warn(new_value, (*entry).name) };
    let Ok(seconds) = u64::try_from(seconds) else {
        // SAFETY: a format string with no conversions.
        unsafe {
            php_error_docref(
                std::ptr::null(),
                E_WARNING as c_int,
                c"oracledb.pool_idle_timeout must be greater than or equal to 0".as_ptr(),
            );
        }
        return FAILURE;
    };
    POOL_IDLE_TIMEOUT_SECONDS.store(seconds, Ordering::Relaxed);
    SUCCESS
}

pub fn register(module_number: i32) {
    IniEntryDef::register(ENTRIES.as_slice(), module_number);
}

/// MSHUTDOWN: PHP leaves this to a module that has its own MSHUTDOWN, and a
/// module loaded again in the same process (FrankenPHP) registers them anew.
pub fn unregister(module_number: i32) {
    // SAFETY: the entries `register` added for this module.
    unsafe { zend_unregister_ini_entries(module_number) };
}

/// MINFO: the Directive / Local Value / Master Value table.
pub fn display(module: *mut ModuleEntry) {
    // SAFETY: the module PHP passed to MINFO.
    unsafe { display_ini_entries(module) };
}

/// `oracledb.pool_idle_timeout`, in seconds: how long a Pool nobody uses
/// stays open (spec #32 §3). Zero keeps every Pool until MSHUTDOWN.
pub fn pool_idle_timeout() -> u64 {
    POOL_IDLE_TIMEOUT_SECONDS.load(Ordering::Relaxed)
}
