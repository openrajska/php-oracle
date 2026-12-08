<?php

// The bind classes the PHPTs pass, as Core declares them: the Extension
// reads the type from the class name, the value from `value` and an Object
// type from `name`.

namespace Rajska\Oracle\Database\Binds {
    interface Bindable
    {
    }
}

namespace Rajska\Oracle\Database\Binds\In {
    final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
    {
        public function __construct(public readonly string $value)
        {
        }
    }

    final class Collection implements \Rajska\Oracle\Database\Binds\Bindable
    {
        public function __construct(public readonly string $name, public readonly ?array $value)
        {
        }
    }
}

namespace Rajska\Oracle\Database\Binds\Out {
    final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
    {
    }

    final class Collection implements \Rajska\Oracle\Database\Binds\Bindable
    {
        public function __construct(public readonly string $name)
        {
        }
    }

    final class RefCursor implements \Rajska\Oracle\Database\Binds\Bindable
    {
    }
}
