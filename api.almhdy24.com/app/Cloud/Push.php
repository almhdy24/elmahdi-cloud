<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Push notification devices (Firebase Cloud Messaging), app side. One row per FCM token, grouped by an installation id
 * (an HMAC of the installation key, so the raw key is never stored). Topics are our own labels per installation; sending
 * selects tokens in SQL and calls FCM per token, so no FCM topic subscription is ever made.
 *
 * Tables live in the control database (outside restorable app snapshots). SQLite creates them on first use; MySQL gets
 * them from control-mysql.sql, which must keep the same column order. Apps must not send personal data in topics.
 */
final class Push
{
    public const PLATFORMS=['android','ios','web','macos'];
    public const MAX_TOKENS=3;          // per installation; registering a fourth drops the least recently seen
    public const MAX_TOPICS=20;         // per installation
    public const MAX_DEVICES=5000;      // per app: also the largest audience of one send
    public const TOPIC='/^[a-z][a-z0-9_-]{1,39}$/D';

    public function __construct(private Db $db,private array $project,private array $app,private string $secret) {}

    public static function install(Db $db): void
    {
        if ($db->has('table','push_messages') && $db->has('table','push_tokens_cache')) return;
        $db->query('CREATE TABLE IF NOT EXISTS push_devices(id INTEGER PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,installation TEXT NOT NULL,token_hash TEXT NOT NULL,token TEXT NOT NULL,
            platform TEXT NOT NULL,app_version TEXT NOT NULL,vkey TEXT NOT NULL,locale TEXT NOT NULL,subject TEXT,enabled INTEGER NOT NULL,created INTEGER NOT NULL,seen INTEGER NOT NULL,
            UNIQUE(pid,app,token_hash))');
        $db->query('CREATE INDEX IF NOT EXISTS push_by_installation ON push_devices(pid,app,installation)');
        $db->query('CREATE INDEX IF NOT EXISTS push_by_account ON push_devices(pid,app,subject)');
        $db->query('CREATE TABLE IF NOT EXISTS push_topics(pid TEXT NOT NULL,app TEXT NOT NULL,topic TEXT NOT NULL,installation TEXT NOT NULL,created INTEGER NOT NULL,PRIMARY KEY(pid,app,topic,installation))');
        $db->query('CREATE INDEX IF NOT EXISTS push_topics_by_installation ON push_topics(pid,app,installation)');
        $db->query('CREATE TABLE IF NOT EXISTS push_messages(id TEXT PRIMARY KEY,pid TEXT NOT NULL,app TEXT NOT NULL,created INTEGER NOT NULL,audience TEXT NOT NULL,title TEXT NOT NULL,body TEXT NOT NULL,
            data TEXT NOT NULL,link TEXT NOT NULL,ttl INTEGER NOT NULL,priority TEXT NOT NULL,state TEXT NOT NULL,upto INTEGER NOT NULL,resume_id INTEGER NOT NULL,total INTEGER NOT NULL,
            targeted INTEGER NOT NULL,accepted INTEGER NOT NULL,failed INTEGER NOT NULL,removed INTEGER NOT NULL,lease INTEGER NOT NULL,finished INTEGER,error TEXT)');
        $db->query('CREATE INDEX IF NOT EXISTS push_message_list ON push_messages(pid,app,created)');
        $db->query('CREATE TABLE IF NOT EXISTS push_tokens_cache(pid TEXT PRIMARY KEY,credential TEXT NOT NULL,token TEXT NOT NULL,expires INTEGER NOT NULL)');
    }

    /** "1.2.3" and "1.2.3+4" sort as text after this: four zero padded numbers. Same dotted-number rule as Flags. */
    public static function versionKey(string $v): string
    {
        Fault::check(preg_match('/^\d{1,6}(\.\d{1,6}){0,3}(\+\d{1,9})?$/D',$v)===1,'invalid_version');
        $parts=array_pad(array_map('intval',explode('.',explode('+',$v)[0])),4,0);
        return implode('.',array_map(static fn($n)=>str_pad((string)$n,6,'0',STR_PAD_LEFT),$parts));
    }

    public static function topicName(mixed $t): string
    {
        // A topic is a public label shared by many devices. Anything that looks like an address, a number or an id is refused.
        Fault::check(is_string($t) && preg_match(self::TOPIC,$t)===1 && !preg_match('/\d{6,}/',$t) && !preg_match('/^[a-f0-9-]{24,}$/D',$t),'invalid_topic');
        return $t;
    }

    private function installation(string $key): string
    {
        return hash_hmac('sha256','push/v1/'.$this->project['id'].'/'.$key,$this->secret);
    }

    /** @return array<string,mixed> */
    public function handle(string $part,array $in,string $installationKey,?string $subject): array
    {
        Fault::check(preg_match('/^[a-f0-9]{64}$/D',$installationKey)===1,'installation_required');
        self::install($this->db);
        $installation=$this->installation($installationKey);
        return match($part) {
            'register'=>$this->register($in,$installation,$subject),
            'unregister'=>$this->unregister($in,$installation),
            'topics'=>$this->topics($in,$installation),
            'preferences'=>$this->preferences($in,$installation),
            default=>throw new Fault('unknown_action',404),
        };
    }

    private function topicList(mixed $v,bool $required=false): array
    {
        if ($v===null && !$required) return [];
        Fault::check(is_array($v) && array_is_list($v) && count($v)<=self::MAX_TOPICS,'invalid_topic');
        return array_values(array_unique(array_map([self::class,'topicName'],$v)));
    }

    private function topicsOf(string $installation): array
    {
        return array_column($this->db->rows('SELECT topic FROM push_topics WHERE pid=? AND app=? AND installation=? ORDER BY topic',[$this->project['id'],$this->app['slug'],$installation]),'topic');
    }

    private function forget(string $installation): void
    {
        $pid=$this->project['id'];
        $slug=$this->app['slug'];
        if (!$this->db->one('SELECT 1 x FROM push_devices WHERE pid=? AND app=? AND installation=?',[$pid,$slug,$installation])) {
            $this->db->query('DELETE FROM push_topics WHERE pid=? AND app=? AND installation=?',[$pid,$slug,$installation]);
        }
    }

    private function subscribe(string $installation,array $add,array $remove): void
    {
        $pid=$this->project['id'];
        $slug=$this->app['slug'];
        $now=time();
        foreach ($remove as $topic) $this->db->query('DELETE FROM push_topics WHERE pid=? AND app=? AND topic=? AND installation=?',[$pid,$slug,$topic,$installation]);
        foreach ($add as $topic) $this->db->query('INSERT OR IGNORE INTO push_topics(pid,app,topic,installation,created) VALUES(?,?,?,?,?)',[$pid,$slug,$topic,$installation,$now]);
        Fault::check(count($this->topicsOf($installation))<=self::MAX_TOPICS,'topic_limit');
    }

    private function register(array $in,string $installation,?string $subject): array
    {
        Fault::check(!array_diff(array_keys($in),['token','platform','app_version','locale','topics']),'invalid_input');
        $token=$in['token'] ?? null;
        Fault::check(is_string($token) && preg_match('/^[A-Za-z0-9_:.\-]{20,4096}$/D',$token)===1,'invalid_token');
        $platform=$in['platform'] ?? null;
        Fault::check(is_string($platform) && in_array($platform,self::PLATFORMS,true),'invalid_platform');
        $version=$in['app_version'] ?? '';
        Fault::check(is_string($version),'invalid_version');
        $vkey=$version==='' ? '' : self::versionKey($version);
        $locale=$in['locale'] ?? '';
        Fault::check(is_string($locale) && ($locale==='' || preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8}){0,2}$/D',$locale)),'invalid_locale');
        Fault::check(strlen($locale)<=16 && strlen($version)<=32,'invalid_input');
        $topics=$this->topicList($in['topics'] ?? null);
        $pid=$this->project['id'];
        $slug=$this->app['slug'];
        $hash=hash('sha256',$token);
        $now=time();
        return $this->db->atomic(function () use ($token,$hash,$platform,$version,$vkey,$locale,$topics,$installation,$subject,$pid,$slug,$now) {
            // The installation's own opt-out carries over to a new token.
            $pref=$this->db->one('SELECT min(enabled) e FROM push_devices WHERE pid=? AND app=? AND installation=? AND token_hash<>?',[$pid,$slug,$installation,$hash]);
            $enabled=isset($pref['e']) ? (int)$pref['e'] : 1;
            $row=$this->db->one('SELECT id,installation FROM push_devices WHERE pid=? AND app=? AND token_hash=?',[$pid,$slug,$hash]);
            if ($row) {
                // A token that shows up under another installation (reinstall with a new key, restored phone) moves there.
                $this->db->query('UPDATE push_devices SET installation=?,platform=?,app_version=?,vkey=?,locale=?,subject=?,enabled=?,seen=? WHERE id=?',
                    [$installation,$platform,$version,$vkey,$locale,$subject,$enabled,$now,$row['id']]);
                if ($row['installation']!==$installation) $this->forget($row['installation']);
            } else {
                Fault::check($this->db->one('SELECT count(*) n FROM push_devices WHERE pid=? AND app=?',[$pid,$slug])['n']<self::MAX_DEVICES,'device_limit',409);
                $this->db->query('INSERT INTO push_devices(pid,app,installation,token_hash,token,platform,app_version,vkey,locale,subject,enabled,created,seen) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$pid,$slug,$installation,$hash,$token,$platform,$version,$vkey,$locale,$subject,$enabled,$now,$now]);
            }
            // At most MAX_TOKENS per installation: the token just written always stays, the least recently seen go.
            $rows=$this->db->rows('SELECT id FROM push_devices WHERE pid=? AND app=? AND installation=? ORDER BY CASE WHEN token_hash=? THEN 1 ELSE 0 END DESC,seen DESC,id DESC',[$pid,$slug,$installation,$hash]);
            foreach (array_slice($rows,self::MAX_TOKENS) as $old) $this->db->query('DELETE FROM push_devices WHERE id=?',[$old['id']]);
            if ($topics) $this->subscribe($installation,$topics,[]);
            return ['registered'=>true,'enabled'=>(bool)$enabled,'tokens'=>min(count($rows),self::MAX_TOKENS),'topics'=>$this->topicsOf($installation)];
        });
    }

    private function unregister(array $in,string $installation): array
    {
        Fault::check(!array_diff(array_keys($in),['token']),'invalid_input');
        $token=$in['token'] ?? null;
        Fault::check($token===null || (is_string($token) && preg_match('/^[A-Za-z0-9_:.\-]{20,4096}$/D',$token)===1),'invalid_token');
        $pid=$this->project['id'];
        $slug=$this->app['slug'];
        return $this->db->atomic(function () use ($token,$installation,$pid,$slug) {
            // Only this installation's own tokens: a token known to someone else is not theirs to remove.
            $removed=$token===null
                ? $this->db->query('DELETE FROM push_devices WHERE pid=? AND app=? AND installation=?',[$pid,$slug,$installation])->rowCount()
                : $this->db->query('DELETE FROM push_devices WHERE pid=? AND app=? AND installation=? AND token_hash=?',[$pid,$slug,$installation,hash('sha256',$token)])->rowCount();
            $this->forget($installation);
            return ['removed'=>$removed];
        });
    }

    private function registered(string $installation): void
    {
        Fault::check($this->db->one('SELECT 1 x FROM push_devices WHERE pid=? AND app=? AND installation=?',[$this->project['id'],$this->app['slug'],$installation]),'not_registered',404);
    }

    private function topics(array $in,string $installation): array
    {
        Fault::check(!array_diff(array_keys($in),['subscribe','unsubscribe']) && ($in['subscribe'] ?? $in['unsubscribe'] ?? null)!==null,'invalid_input');
        $add=$this->topicList($in['subscribe'] ?? null);
        $remove=$this->topicList($in['unsubscribe'] ?? null);
        Fault::check(!array_intersect($add,$remove),'invalid_topic');
        return $this->db->atomic(function () use ($installation,$add,$remove) {
            $this->registered($installation);
            $this->subscribe($installation,$add,$remove);
            return ['topics'=>$this->topicsOf($installation)];
        });
    }

    private function preferences(array $in,string $installation): array
    {
        Fault::check(!array_diff(array_keys($in),['enabled']) && is_bool($in['enabled'] ?? null),'invalid_input');
        return $this->db->atomic(function () use ($in,$installation) {
            $this->registered($installation);
            $this->db->query('UPDATE push_devices SET enabled=? WHERE pid=? AND app=? AND installation=?',[(int)$in['enabled'],$this->project['id'],$this->app['slug'],$installation]);
            return ['enabled'=>$in['enabled']];
        });
    }
}
