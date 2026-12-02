<?php

// The bind classes the PHPTs pass, as Core declares them: the Extension
// reads the type from the class name and the value from `value`.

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
}

namespace Rajska\Oracle\Database\Binds\Out {
    final class Clob implements \Rajska\Oracle\Database\Binds\Bindable
    {
    }

    final class RefCursor implements \Rajska\Oracle\Database\Binds\Bindable
    {
    }
}
