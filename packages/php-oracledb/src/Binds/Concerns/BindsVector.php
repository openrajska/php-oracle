<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Binds\Concerns;

use Rajska\Oracle\Database\DataType\SparseVector;
use Rajska\Oracle\Database\DataType\VectorFormat;
use SensitiveParameter;

/**
 * The constructor of the VECTOR binds that send values.
 *
 * @internal
 */
trait BindsVector
{
    /** @var SparseVector|list<float|int>|null */
    public readonly SparseVector | array | null $value;

    /**
     * @param SparseVector|list<float|int>|null $values
     */
    public function __construct(
        #[SensitiveParameter]
        SparseVector | array | null $values,
        public readonly VectorFormat $format = VectorFormat::Float64,
    ) {
        $this->value = $values;
    }
}
