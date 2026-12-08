<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests\Driver;

use PHPUnit\Framework\Attributes\After;
use Rajska\Oracle\Database\Driver\ExtensionManager;
use ReflectionClass;
use RuntimeException;
use WeakMap;

/**
 * What a test of connecting sets up besides the code under test: the
 * targets it connects to (a descriptor, a tnsnames.ora, a TLS wallet, a
 * connect string from the environment) and a look at what the
 * ExtensionManager still holds of a config.
 */
trait InteractsWithConnectConfig
{
    /** @var list<string> */
    private array $tnsDirectories = [];

    /** TNS_ADMIN before tnsAdmin() changed it; null while it is unchanged. */
    private false | string | null $tnsAdminBefore = null;

    /**
     * The same target as an Easy Connect string such as `oracle:1521/FREEPDB1`,
     * as a full descriptor.
     */
    public function descriptor(string $easyConnect): string
    {
        if (preg_match('~^([^:/]+)(?::(\d+))?/([\w.]+)$~', $easyConnect, $m) !== 1) {
            throw new RuntimeException("Not a plain Easy Connect string: $easyConnect");
        }

        return \sprintf(
            '(DESCRIPTION=(ADDRESS=(PROTOCOL=TCP)(HOST=%s)(PORT=%d))(CONNECT_DATA=(SERVICE_NAME=%s)))',
            $m[1],
            $m[2] !== '' ? (int) $m[2] : 1521,
            $m[3],
        );
    }

    /**
     * A new directory holding a tnsnames.ora with these entries, removed
     * after the test.
     *
     * @param array<string, string> $entries
     */
    public function tnsnames(array $entries): string
    {
        $directory = sys_get_temp_dir() . '/rajska-tns-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->tnsDirectories[] = $directory;

        $text = "# Written by the Driver tests.\n";
        foreach ($entries as $names => $value) {
            $text .= "$names =\n  $value\n\n";
        }
        file_put_contents("$directory/tnsnames.ora", $text);

        return $directory;
    }

    /**
     * Points TNS_ADMIN at a new tnsnames.ora with these entries until the
     * test ends.
     *
     * @param array<string, string> $entries
     */
    public function tnsAdmin(array $entries): void
    {
        $this->tnsAdminBefore ??= getenv('TNS_ADMIN');
        putenv('TNS_ADMIN=' . $this->tnsnames($entries));
    }

    /**
     * A connect string from the environment; the test is skipped when it is
     * not set.
     */
    public function connectString(string $variable): string
    {
        $value = getenv($variable);
        if ($value === false || $value === '') {
            self::markTestSkipped("Set $variable to run this test.");
        }

        return $value;
    }

    /**
     * A client wallet directory of fixtures/tls/client: ca, mtls,
     * mtls-encrypted, p12 or sso.
     */
    public function wallet(string $name): string
    {
        $path = \dirname(__DIR__, 4) . '/fixtures/tls/client/' . $name;
        if (! is_dir($path)) {
            throw new RuntimeException("No client wallet at $path.");
        }

        return $path;
    }

    /**
     * Whether a static property of the ExtensionManager still holds $secret,
     * in any array or WeakMap inside it.
     */
    public function adapterHolds(string $secret): bool
    {
        $holds = static function (mixed $value) use (&$holds, $secret): bool {
            if ($value === $secret) {
                return true;
            }
            if (\is_array($value) || $value instanceof WeakMap) {
                foreach ($value as $element) {
                    if ($holds($element)) {
                        return true;
                    }
                }
            }

            return false;
        };

        return $holds(new ReflectionClass(ExtensionManager::class)->getStaticProperties());
    }

    #[After]
    public function restoreTnsAdmin(): void
    {
        if ($this->tnsAdminBefore !== null) {
            putenv($this->tnsAdminBefore === false ? 'TNS_ADMIN' : "TNS_ADMIN=$this->tnsAdminBefore");
            $this->tnsAdminBefore = null;
        }
        foreach ($this->tnsDirectories as $directory) {
            foreach (glob("$directory/*") ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        $this->tnsDirectories = [];
    }
}
