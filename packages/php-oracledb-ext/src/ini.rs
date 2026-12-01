//! The Extension's INI settings. Each is process-wide and read once, so
//! only php.ini (or `-d`) can set it.

use ext_php_rs::flags::IniEntryPermission;
use ext_php_rs::zend::{IniEntryDef, IniEntryDefs, ModuleEntry};

const POOL_IDLE_TIMEOUT: &std::ffi::CStr = c"oracledb.pool_idle_timeout";

static ENTRIES: IniEntryDefs<2> = IniEntryDefs::new([
    IniEntryDef::new(POOL_IDLE_TIMEOUT, c"600", IniEntryPermission::System),
    IniEntryDef::end(),
]);

unsafe extern "C" {
    fn zend_ini_long(name: *const std::ffi::c_char, name_length: usize, orig: i32) -> i64;
    fn zend_unregister_ini_entries(module_number: i32);
    fn display_ini_entries(module: *mut ModuleEntry);
}

/// MINIT.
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
/// stays open (spec #32 §3). Zero, or a value that is not a positive
/// integer, keeps every Pool until MSHUTDOWN.
pub fn pool_idle_timeout() -> u64 {
    // SAFETY: a registered entry, read by its name without the NUL.
    let seconds = unsafe {
        zend_ini_long(
            POOL_IDLE_TIMEOUT.as_ptr(),
            POOL_IDLE_TIMEOUT.count_bytes(),
            0,
        )
    };
    u64::try_from(seconds).unwrap_or(0)
}
