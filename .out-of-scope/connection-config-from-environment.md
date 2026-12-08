# ConnectionConfig read from the environment

`ConnectionConfig` does not read its fields from environment variables.
The caller reads the environment and passes the values in.

## Why this is out of scope

No driver does this: Laravel's Connectors, Doctrine DBAL's DriverManager,
PDO and python-oracledb all take the values they are given. The environment
is read one layer up, in the application's config (Laravel's
`config/database.php`: `'username' => env('DB_USERNAME')`) or in the test
suite (DBAL's `TestUtil::getConnectionParams()`, PDO's `PDOTest::factory()`,
python-oracledb's `get_connection(**kwargs)`).

The suite's `TestCase::config()` is that same pattern. Its
`@phpstan-ignore argument.type` is the cost of spreading overrides into a
typed constructor, where the others merge an array.

## Prior requests

- #134: "ConnectionConfig: read its defaults from the environment"
