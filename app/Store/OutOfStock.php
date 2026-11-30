<?php

namespace App\Store;

use RuntimeException;

/** An order asks for more than a counted stock holds. Nothing was taken: the transaction around it rolls back. */
final class OutOfStock extends RuntimeException
{
    public function __construct(public readonly string $label, public readonly int $left)
    {
        parent::__construct($left > 0 ? "Stok {$label} tinggal {$left}." : "Stok {$label} habis.");
    }
}
