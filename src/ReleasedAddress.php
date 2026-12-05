<?php

declare(strict_types=1);

namespace EmailIntegrity;

/** What SuppressedAddress::release() lifted. */
final readonly class ReleasedAddress
{
    public function __construct(
        /** The rows deleted: 0 when nothing here blocked the address. */
        public int $rows,
        /**
         * Whether to remove the address from the mail provider's list too, or its next send is suppressed again:
         * false only when rows were lifted and all were `invalid`.
         */
        public bool $heldByProvider,
    ) {}
}
