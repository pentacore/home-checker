<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use Illuminate\Database\PostgresConnection as BaseConnection;
use PDOException;
use Throwable;

/**
 * The connection every query goes through. Its errors never repeat the values of a row (`PostgresError`), so that whatever
 * comes to hold one, be it a log, a failed job or a console, holds nothing personal. Laravel leaves the bindings out of the SQL by
 * itself (`mask_bindings_in_exception_messages`).
 */
final class PostgresConnection extends BaseConnection
{
    /**
     * The error of a query is cleaned before Laravel makes its `QueryException` of it.
     *
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     */
    protected function runQueryCallback($query, $bindings, Closure $callback): mixed
    {
        return parent::runQueryCallback($query, $bindings, fn (string $query, array $bindings): mixed => $this->withoutValues(
            fn (): mixed => $callback($query, $bindings),
        ));
    }

    /**
     * A deferred constraint fails only here, with no query and so with no `QueryException`.
     */
    public function commit(): void
    {
        $this->withoutValues(fn () => parent::commit());
    }

    /**
     * The same, for the commit of `transaction()`.
     *
     * @param  int  $currentAttempt
     * @param  int  $maxAttempts
     */
    protected function handleCommitTransactionException(Throwable $e, $currentAttempt, $maxAttempts): void
    {
        parent::handleCommitTransactionException($e instanceof PDOException ? PostgresError::withoutValues($e) : $e, $currentAttempt, $maxAttempts);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function withoutValues(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (PDOException $pdoException) {
            throw PostgresError::withoutValues($pdoException);
        }
    }
}
