<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Compares the MySQL console schema file (control-mysql.sql, which already includes every migration) with what a live database
 * holds, for preflight.php (A6). A forgotten migration shows up as a missing table or column. Never reads or prints data.
 */
final class SchemaCheck
{
    /** @return array<string,list<string>> table => column names, from CREATE TABLE statements */
    public static function expected(string $sql): array
    {
        $out = [];
        preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as $i => [$table]) {
            // The body runs from the opening parenthesis to its matching close.
            $start = $m[0][$i][1] + strlen($m[0][$i][0]);
            $depth = 1;
            for ($at = $start; $at < strlen($sql) && $depth > 0; $at++) {
                if ($sql[$at] === '(') $depth++;
                elseif ($sql[$at] === ')') $depth--;
            }
            $body = substr($sql, $start, $at - $start - 1);
            // Drop every parenthesised part (types, defaults, key lists) so the remaining commas separate definitions.
            do { $body = preg_replace('/\([^()]*\)/', '', $body, -1, $n); } while ($n > 0);
            $columns = [];
            foreach (explode(',', $body) as $part) {
                if (!preg_match('/^\s*`?([A-Za-z0-9_]+)`?/', $part, $c)) continue;
                if (in_array(strtoupper($c[1]), ['PRIMARY','UNIQUE','KEY','INDEX','CONSTRAINT','FOREIGN','CHECK','FULLTEXT'], true)) continue;
                $columns[] = $c[1];
            }
            $out[$table] = $columns;
        }
        return $out;
    }

    /**
     * @param array<string,list<string>> $expected
     * @param array<string,list<string>> $actual table => columns as the database reports them
     * @return list<string> "table" for a missing table, "table.column" for a missing column
     */
    public static function missing(array $expected, array $actual): array
    {
        $lower = [];
        foreach ($actual as $t => $cols) $lower[strtolower($t)] = array_map('strtolower', $cols);
        $out = [];
        foreach ($expected as $table => $columns) {
            $have = $lower[strtolower($table)] ?? null;
            if ($have === null) { $out[] = $table; continue; }
            foreach ($columns as $c) if (!in_array(strtolower($c), $have, true)) $out[] = $table.'.'.$c;
        }
        return $out;
    }
}
