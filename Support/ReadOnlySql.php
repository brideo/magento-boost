<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Lexical read-only guard for SQL, ported from Laravel Boost's DatabaseQuery. This is the
 * first of two layers: the query also runs inside a READ ONLY transaction that is always
 * rolled back, so MySQL itself refuses writes this guard might miss.
 */
class ReadOnlySql
{
    private const ALLOWED_FIRST = ['SELECT', 'SHOW', 'EXPLAIN', 'DESCRIBE', 'DESC', 'WITH', 'VALUES', 'TABLE'];
    private const WRITE_WORDS = 'DELETE|UPDATE|DROP|ALTER|TRUNCATE|RENAME|CREATE|MERGE|GRANT|REVOKE|LOCK|UNLOCK|CALL|DO|HANDLER|LOAD|SET|INSTALL|UNINSTALL|FLUSH|RESET|KILL|SHUTDOWN|OPTIMIZE|REPAIR|ANALYZE';

    public static function check(string $sql): ?string
    {
        if (str_contains($sql, '/*!')) {
            return 'MySQL executable comments (/*! ... */) are not allowed.';
        }
        $stripped = self::stripLiteralsAndComments($sql);
        $stripped = rtrim(trim($stripped), ';');
        if ($stripped === '') {
            return 'Please pass a valid query.';
        }
        if (str_contains($stripped, ';')) {
            return 'Only a single statement is allowed.';
        }
        $first = strtoupper((string) strtok(ltrim($stripped, '( '), " \t\n\r("));
        if (!in_array($first, self::ALLOWED_FIRST, true)) {
            return 'Only read-only queries are allowed (SELECT, SHOW, EXPLAIN, DESCRIBE, WITH ... SELECT).';
        }
        if ($first === 'WITH' && !preg_match('/\)\s*SELECT\b/i', $stripped)) {
            return 'WITH must be followed by SELECT.';
        }
        if (preg_match('/(^|[\s(),])(' . self::WRITE_WORDS . ')\b/i', $stripped, $m)
            && !($first === 'SHOW' || ($first === 'EXPLAIN' && strtoupper($m[2]) === 'ANALYZE' && false))
        ) {
            return 'Write keyword "' . strtoupper($m[2]) . '" is not allowed in a read-only query.';
        }
        if (preg_match('/\b(INSERT|REPLACE)\b(?!\s*\()/i', $stripped)) {
            return 'INSERT/REPLACE are not allowed.';
        }
        if (preg_match('/\bINTO\b/i', $stripped)) {
            return 'INTO (OUTFILE/DUMPFILE/variables) is not allowed.';
        }
        if (preg_match('/\b(SLEEP|BENCHMARK|GET_LOCK|LOAD_FILE)\s*\(/i', $stripped)) {
            return 'That function is not allowed.';
        }
        if (preg_match('/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $stripped)) {
            return 'Locking reads are not allowed.';
        }
        return null;
    }

    /** Replace string literals, quoted identifiers and comments with spaces. */
    public static function stripLiteralsAndComments(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === '-' && $next === '-' || $c === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                $out .= ' ';
                continue;
            }
            if ($c === "'" || $c === '"') {
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $c) {
                        if (($sql[$i + 1] ?? '') === $c) {
                            $i += 2;
                            continue;
                        }
                        break;
                    }
                    $i++;
                }
                $out .= " '' ";
                continue;
            }
            if ($c === '`') {
                $end = strpos($sql, '`', $i + 1);
                $i = $end === false ? $length : $end;
                $out .= ' ident ';
                continue;
            }
            $out .= $c;
        }
        return $out;
    }
}
