<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Event insights (D5 to D8) from bounded aggregates, sized for an app with tens of thousands of installations on a shared host:
 *
 *  - ev_props     counts per event, property and value per day (at most 10 properties and 50 values each a day; more: "(other)")
 *  - ev_versions  counts per event and app version per day (at most 20 versions a day; more: "(other)")
 *  - ev_installs  one row per installation: first and last active day and a bitmap of active days since the first (retention)
 *  - ev_active    exact daily active and new installations (counted when an installation is first seen that day)
 *  - ev_uniques   a HyperLogLog sketch (1024 registers) per event and day: distinct installations, about 3 % error
 *  - ev_firsts    the first day each installation sent each event (ordered funnels)
 *
 * The installation key is never stored: only an HMAC of it with the server secret. Platform needs no column: every app
 * registration has one platform, so the split by app is the split by platform. Recording never fails the request.
 * On MySQL the tables come from migrations/2026-12-23-event-insights.mysql.sql; until then nothing is recorded.
 */
final class EventInsights
{
    public const TABLES = ['ev_props','ev_versions','ev_installs','ev_active','ev_uniques','ev_firsts'];
    private const M = 1024;          // HyperLogLog registers
    private const KEEP_DAYS = 90;    // daily tables; installs and firsts are bounded by the number of installations
    private const MAX_PROPS = 5;     // per event in a request
    private const PROPS_A_DAY = 10;  // distinct property names per event and day
    private const VALUES_A_DAY = 50; // distinct values per property and day
    private const VERSIONS_A_DAY = 20;

    private int $now;

    public function __construct(private Db $db, private string $secret, ?int $now = null)
    {
        $this->now = $now ?? time();
    }

    public static function ready(Db $db): bool
    {
        if ($db instanceof Store && !$db->has('table', 'ev_firsts')) {
            $db->query('CREATE TABLE IF NOT EXISTS ev_props(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,name TEXT NOT NULL,prop TEXT NOT NULL,value TEXT NOT NULL,count INTEGER NOT NULL,PRIMARY KEY(pid,app,day,name,prop,value))');
            $db->query('CREATE TABLE IF NOT EXISTS ev_versions(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,name TEXT NOT NULL,version TEXT NOT NULL,count INTEGER NOT NULL,PRIMARY KEY(pid,app,day,name,version))');
            $db->query('CREATE TABLE IF NOT EXISTS ev_installs(pid TEXT NOT NULL,app TEXT NOT NULL,inst TEXT NOT NULL,first_day TEXT NOT NULL,last_day TEXT NOT NULL,bits INTEGER NOT NULL,PRIMARY KEY(pid,app,inst))');
            $db->query('CREATE INDEX IF NOT EXISTS ev_installs_first ON ev_installs(pid,app,first_day)');
            $db->query('CREATE TABLE IF NOT EXISTS ev_active(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,active INTEGER NOT NULL,new INTEGER NOT NULL,PRIMARY KEY(pid,app,day))');
            $db->query('CREATE TABLE IF NOT EXISTS ev_uniques(pid TEXT NOT NULL,app TEXT NOT NULL,day TEXT NOT NULL,name TEXT NOT NULL,regs TEXT NOT NULL,PRIMARY KEY(pid,app,day,name))');
            $db->query('CREATE TABLE IF NOT EXISTS ev_firsts(pid TEXT NOT NULL,app TEXT NOT NULL,inst TEXT NOT NULL,name TEXT NOT NULL,day TEXT NOT NULL,PRIMARY KEY(pid,app,inst,name))');
            $db->query('CREATE INDEX IF NOT EXISTS ev_firsts_day ON ev_firsts(pid,app,name,day)');
        }
        foreach (self::TABLES as $t) if (!$db->has('table', $t)) return false;
        return true;
    }

    /**
     * The `/events` body: `events` holds names (as before) or `{name, props}` objects; an optional `version` is the app version.
     * @return array{0:list<string>,1:list<array{name:string,props:array<string,string>}>,2:string} names for the meter, events, version
     */
    public static function parse(array $in): array
    {
        $raw = $in['events'] ?? null;
        Fault::check(is_array($raw) && array_is_list($raw) && count($raw) >= 1 && count($raw) <= 25, 'invalid_events');
        $names = [];
        $events = [];
        foreach ($raw as $e) {
            $name = is_array($e) ? ($e['name'] ?? null) : $e;
            Fault::check(is_string($name) && preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $name), 'invalid_event');
            $props = [];
            if (is_array($e)) {
                Fault::check(!array_diff(array_keys($e), ['name', 'props']), 'invalid_event');
                $given = $e['props'] ?? [];
                Fault::check(is_array($given) && count($given) <= self::MAX_PROPS, 'invalid_event');
                foreach ($given as $k => $value) {
                    Fault::check(is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $k) === 1, 'invalid_event');
                    if (is_bool($value)) $value = $value ? 'true' : 'false';
                    elseif (is_int($value) || is_float($value)) $value = (string)$value;
                    Fault::check(is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 64 && !str_contains($value, "\0"), 'invalid_event');
                    $props[$k] = trim($value);
                }
            }
            $names[] = $name;
            $events[] = ['name' => $name, 'props' => $props];
        }
        $version = Flags::coreVersion($in['version'] ?? '');
        Fault::check(is_string($version) && ($version === '' || preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/D', $version)), 'invalid_version');
        return [$names, $events, $version];
    }

    /** Records events the meter accepted (names counted today). Errors are logged by nobody and never reach the client. */
    public function record(array $app, array $events, string $installation, string $version): void
    {
        try {
            if (!self::ready($this->db)) return;
            (new Meter($this->db, $app))->transaction(fn() => $this->write($app, $events, $installation, $version));
        } catch (\Throwable) {
        }
    }

    private function write(array $app, array $events, string $installation, string $version): void
    {
        [$pid, $slug, $day] = [$app['pid'], $app['slug'], gmdate('Y-m-d', $this->now)];
        $counted = array_flip(array_map(fn($m) => substr($m, 6), array_column($this->db->rows("SELECT metric FROM usage_daily WHERE pid=? AND app=? AND day=? AND metric LIKE 'event.%'", [$pid, $slug, $day]), 'metric')));
        $events = array_values(array_filter($events, fn($e) => isset($counted[$e['name']])));
        if (!$events) return;
        $names = array_count_values(array_column($events, 'name'));
        if ($version !== '') {
            foreach ($names as $name => $n) {
                $v = $this->capped("SELECT count(*) n FROM ev_versions WHERE pid=? AND app=? AND day=? AND name=?", "SELECT 1 FROM ev_versions WHERE pid=? AND app=? AND day=? AND name=? AND version=?", [$pid, $slug, $day, $name], $version, self::VERSIONS_A_DAY);
                $this->db->query('INSERT INTO ev_versions(pid,app,day,name,version,count) VALUES(?,?,?,?,?,?) ON CONFLICT(pid,app,day,name,version) DO UPDATE SET count=count+excluded.count', [$pid, $slug, $day, $name, $v, $n]);
            }
        }
        foreach ($events as $e) {
            foreach ($e['props'] as $prop => $value) {
                $known = $this->db->one('SELECT 1 FROM ev_props WHERE pid=? AND app=? AND day=? AND name=? AND prop=? LIMIT 1', [$pid, $slug, $day, $e['name'], $prop]);
                if (!$known && (int)$this->db->one('SELECT count(DISTINCT prop) n FROM ev_props WHERE pid=? AND app=? AND day=? AND name=?', [$pid, $slug, $day, $e['name']])['n'] >= self::PROPS_A_DAY) continue;
                $value = $this->capped('SELECT count(*) n FROM ev_props WHERE pid=? AND app=? AND day=? AND name=? AND prop=?', 'SELECT 1 FROM ev_props WHERE pid=? AND app=? AND day=? AND name=? AND prop=? AND value=?', [$pid, $slug, $day, $e['name'], $prop], $value, self::VALUES_A_DAY);
                $this->db->query('INSERT INTO ev_props(pid,app,day,name,prop,value,count) VALUES(?,?,?,?,?,?,1) ON CONFLICT(pid,app,day,name,prop,value) DO UPDATE SET count=count+1', [$pid, $slug, $day, $e['name'], $prop, $value]);
            }
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $installation) !== 1) return;
        $inst = hash_hmac('sha256', $pid."\0".$slug."\0".$installation, $this->secret);
        $this->activity($pid, $slug, $day, $inst);
        foreach (array_keys($names) as $name) {
            $this->db->query('INSERT OR IGNORE INTO ev_firsts(pid,app,inst,name,day) VALUES(?,?,?,?,?)', [$pid, $slug, $inst, $name, $day]);
            $this->unique($pid, $slug, $day, $name, $inst);
        }
    }

    /** The value itself when already counted today or while there is room, else "(other)". */
    private function capped(string $countSql, string $existsSql, array $args, string $value, int $limit): string
    {
        if ($this->db->one($existsSql, [...$args, $value])) return $value;
        return (int)$this->db->one($countSql, $args)['n'] >= $limit ? '(other)' : $value;
    }

    private function activity(string $pid, string $slug, string $day, string $inst): void
    {
        $row = $this->db->one('SELECT first_day,last_day,bits FROM ev_installs WHERE pid=? AND app=? AND inst=?', [$pid, $slug, $inst]);
        if ($row && $row['last_day'] === $day) return;
        if (!$row) {
            $this->db->query('INSERT INTO ev_installs(pid,app,inst,first_day,last_day,bits) VALUES(?,?,?,?,?,1)', [$pid, $slug, $inst, $day, $day]);
        } else {
            $since = intdiv(strtotime($day.' UTC') - strtotime($row['first_day'].' UTC'), 86400);
            $bits = (int)$row['bits'] | ($since >= 0 && $since < 63 ? 1 << $since : 0);
            $this->db->query('UPDATE ev_installs SET last_day=?,bits=? WHERE pid=? AND app=? AND inst=?', [$day, $bits, $pid, $slug, $inst]);
        }
        $first = !$this->db->one('SELECT 1 FROM ev_active WHERE pid=? AND app=? AND day=?', [$pid, $slug, $day]);
        $this->db->query('INSERT INTO ev_active(pid,app,day,active,new) VALUES(?,?,?,1,?) ON CONFLICT(pid,app,day) DO UPDATE SET active=active+1,new=new+excluded.new', [$pid, $slug, $day, $row ? 0 : 1]);
        if ($first) {
            // Once a day per app: drop daily rows past the retention window.
            $cut = gmdate('Y-m-d', $this->now - self::KEEP_DAYS * 86400);
            foreach (['ev_props', 'ev_versions', 'ev_uniques', 'ev_active'] as $t) $this->db->query("DELETE FROM $t WHERE pid=? AND app=? AND day<?", [$pid, $slug, $cut]);
        }
    }

    private function unique(string $pid, string $slug, string $day, string $name, string $inst): void
    {
        $h = hex2bin(hash('sha256', $inst));
        $index = (ord($h[0]) << 2 | ord($h[1]) >> 6) % self::M;
        $bits = str_pad(decbin(hexdec(bin2hex(substr($h, 2, 6)))), 48, '0', STR_PAD_LEFT);
        $first = strpos($bits, '1');
        $rank = $first === false ? 49 : $first + 1;
        $row = $this->db->one('SELECT regs FROM ev_uniques WHERE pid=? AND app=? AND day=? AND name=?', [$pid, $slug, $day, $name]);
        $regs = $row ? hex2bin($row['regs']) : str_repeat("\0", self::M);
        if (ord($regs[$index]) >= $rank) return;
        $regs[$index] = chr($rank);
        $this->db->query('INSERT INTO ev_uniques(pid,app,day,name,regs) VALUES(?,?,?,?,?) ON CONFLICT(pid,app,day,name) DO UPDATE SET regs=excluded.regs', [$pid, $slug, $day, $name, bin2hex($regs)]);
    }

    /** Distinct installations from one or more sketches (their union). */
    public static function estimate(array $hexRegs): int
    {
        if (!$hexRegs) return 0;
        $max = array_fill(0, self::M, 0);
        foreach ($hexRegs as $hex) {
            $r = hex2bin($hex);
            for ($i = 0; $i < self::M; $i++) if (ord($r[$i]) > $max[$i]) $max[$i] = ord($r[$i]);
        }
        $sum = 0.0;
        $zeros = 0;
        foreach ($max as $v) { $sum += 2 ** -$v; if ($v === 0) $zeros++; }
        $e = 0.7213 / (1 + 1.079 / self::M) * self::M * self::M / $sum;
        if ($e <= 2.5 * self::M && $zeros > 0) $e = self::M * log(self::M / $zeros);
        return (int)round($e);
    }

    /**
     * For the Analytics report: daily actives, uniques per event, properties and versions of one event, retention cohorts
     * (day 1 and day 7) and an ordered funnel of up to 5 events. `$app` limits to one app when not empty.
     */
    public static function report(Db $db, string $pid, string $from, string $to, string $app, string $event, array $funnel): ?array
    {
        if (!self::ready($db)) return null;
        $where = 'pid=? AND day BETWEEN ? AND ?'.($app !== '' ? ' AND app=?' : '');
        $args = [$pid, $from, $to, ...($app !== '' ? [$app] : [])];
        $out = ['active' => array_map(fn($r) => ['day' => $r['day'], 'active' => (int)$r['active'], 'new' => (int)$r['new']],
            $db->rows("SELECT day,sum(active) active,sum(new) new FROM ev_active WHERE $where GROUP BY day ORDER BY day", $args))];
        $sketches = [];
        foreach ($db->rows("SELECT name,app,regs FROM ev_uniques WHERE $where", $args) as $r) $sketches[$r['name']][$r['app']][] = $r['regs'];
        $out['uniques'] = [];
        foreach ($sketches as $name => $byApp) {
            // Installations differ between apps, so per-app unions are added up.
            $out['uniques'][] = ['name' => $name, 'uniques' => array_sum(array_map([self::class, 'estimate'], $byApp))];
        }
        usort($out['uniques'], fn($a, $b) => $b['uniques'] <=> $a['uniques'] ?: strcmp($a['name'], $b['name']));
        $out['props'] = $out['versions'] = [];
        if ($event !== '') {
            $out['props'] = array_map(fn($r) => ['prop' => $r['prop'], 'value' => $r['value'], 'count' => (int)$r['count']],
                $db->rows("SELECT prop,value,sum(count) count FROM ev_props WHERE $where AND name=? GROUP BY prop,value ORDER BY prop,count DESC,value LIMIT 500", [...$args, $event]));
            $out['versions'] = array_map(fn($r) => ['version' => $r['version'], 'count' => (int)$r['count']],
                $db->rows("SELECT version,sum(count) count FROM ev_versions WHERE $where AND name=? GROUP BY version ORDER BY count DESC,version LIMIT 50", [...$args, $event]));
        }
        $iwhere = 'pid=? AND first_day BETWEEN ? AND ?'.($app !== '' ? ' AND app=?' : '');
        $today = gmdate('Y-m-d');
        $out['retention'] = array_map(fn($r) => ['day' => $r['first_day'], 'size' => (int)$r['size'],
            'd1' => gmdate('Y-m-d', strtotime($r['first_day'].' UTC') + 86400) < $today ? (int)$r['d1'] : null,
            'd7' => gmdate('Y-m-d', strtotime($r['first_day'].' UTC') + 7 * 86400) < $today ? (int)$r['d7'] : null],
            $db->rows("SELECT first_day,count(*) size,sum(CASE WHEN (bits & 2)>0 THEN 1 ELSE 0 END) d1,sum(CASE WHEN (bits & 128)>0 THEN 1 ELSE 0 END) d7
                FROM ev_installs WHERE $iwhere GROUP BY first_day ORDER BY first_day DESC LIMIT 60", $args));
        $out['funnel'] = [];
        $funnel = array_slice(array_values(array_filter($funnel, fn($n) => is_string($n) && preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $n))), 0, 5);
        for ($k = 1; $k <= count($funnel); $k++) {
            $sql = 'SELECT count(*) n FROM ev_firsts f1';
            $cond = ' WHERE f1.pid=? AND f1.name=? AND f1.day BETWEEN ? AND ?'.($app !== '' ? ' AND f1.app=?' : '');
            $params = [$pid, $funnel[0], $from, $to, ...($app !== '' ? [$app] : [])];
            for ($i = 2; $i <= $k; $i++) {
                $sql .= " JOIN ev_firsts f$i ON f$i.pid=f1.pid AND f$i.app=f1.app AND f$i.inst=f1.inst AND f$i.name=? AND f$i.day>=f".($i - 1).'.day';
            }
            $joinArgs = array_slice($funnel, 1, $k - 1);
            $out['funnel'][] = ['name' => $funnel[$k - 1], 'count' => (int)$db->one($sql.$cond, [...$joinArgs, ...$params])['n']];
        }
        return $out;
    }
}
