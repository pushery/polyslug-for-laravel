<?php

declare(strict_types=1);

namespace Polyslug\Support;

use Illuminate\Database\Query\Builder;

/**
 * How a slug read of an attempt that follows a lost one is prepared.
 *
 * It asks the primary, because a replica may not show yet what the winner wrote. Inside a
 * transaction it also takes a row lock, because a plain read there on MySQL still shows the
 * state the transaction's first read saw.
 *
 * Internal: the write path and the default generator call it.
 *
 * @internal
 */
final class RetryRead
{
    public static function prepare(Builder $query): void
    {
        $query->useWritePdo();

        if ($query->getConnection()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
    }
}
