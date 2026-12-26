<?php

declare(strict_types=1);

namespace App\Database;

use PDOException;

/**
 * An error of PostgreSQL without the values it repeats, which may be someone's personal texts and amounts.
 *
 * What is kept finds the fault: the SQLSTATE, the first line, which names the table and the constraint, and the columns of a
 * key. The lines after it are left out: `DETAIL` has the whole row or the key, and `CONTEXT` the text that was read. An error
 * about a value (class 22) quotes it in the first line too. The original is not the previous exception, since a log follows
 * those.
 */
final class PostgresError extends PDOException
{
    public static function withoutValues(PDOException $error): self
    {
        return $error instanceof self ? $error : new self($error);
    }

    private function __construct(PDOException $error)
    {
        $state = (string) ($error->errorInfo[0] ?? $error->getCode());

        parent::__construct($this->clean($error->getMessage(), $state));

        // PDO's code is the SQLSTATE, a string, which the constructor does not take.
        $this->code = $error->getCode();
        $this->file = $error->getFile();
        $this->line = $error->getLine();
        $this->errorInfo = $error->errorInfo === null ? null : array_map(
            fn (mixed $part): mixed => is_string($part) ? $this->clean($part, $state) : $part,
            $error->errorInfo,
        );
    }

    private function clean(string $message, string $state): string
    {
        // From the first quote to the last one, since the value can hold quotes and lines of its own.
        if (str_starts_with($state, '22')) {
            $message = (string) preg_replace('/".*"/s', '"…"', $message);
        }

        // The columns are what Laravel reads a repeated key's from. The first match is PostgreSQL's own: the values follow it.
        $columns = str_starts_with($state, '23') && preg_match('/\nDETAIL:\s+Key \((.+?)\)=\(/', $message, $matches) === 1
            ? "\nDETAIL:  Key ({$matches[1]})=(…)"
            : '';

        return explode("\n", $message, 2)[0].$columns;
    }
}
