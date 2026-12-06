<?php
/**
 * trade.php（シナリオ4・XA・5）と reshard.php（シナリオ5）が共有する部品。
 *
 * ルーター = 「このプレイヤーはどのシャードにいるか」をアプリが知るための仕組み。NewSQL なら不要な部分。
 * 振り分けの規則（ルート）は次の4つの値で決まる。
 *   mod_old       : 再配置前のシャード数。player_id がこれより大きい側（未移動）は (player_id - 1) % mod_old 番目
 *   mod_new       : 再配置後のシャード数。player_id < migrated_upto（移動済み）は (player_id - 1) % mod_new 番目
 *   migrated_upto : ここより小さい player_id は移動済み。0 なら誰も移動していない
 *   frozen_lo/hi  : 移動中で書き込みを止めているプレイヤーの範囲 [lo, hi)。空なら lo = hi = 0
 * 再配置していないときは mod_old = mod_new = シャード数。
 *
 * ルートの置き場所
 *   - ふだん: 全シャードの lab_meta（読むのはシャード a）。lab prepare / reshard.php が書く
 *   - 再配置中: ルートファイル（JSON）。reshard.php が書き換え、ワーカーは毎回のトレードの前に読み直す。
 *     本番なら設定サービスや ZooKeeper などに当たる部分。ここでは同じタスク内のファイルで代用する
 */

declare(strict_types=1);

function fail(string $msg): never
{
    fwrite(STDERR, basename($_SERVER['SCRIPT_NAME'] ?? 'lab') . ": $msg\n");
    exit(2);
}

/** 標準エラーに時刻付きで出す。$GLOBALS['logTag'] はワーカー番号など（例: w1） */
function logmsg(string $msg): void
{
    fwrite(STDERR, sprintf("[%s %s] %s\n", gmdate('H:i:s'), $GLOBALS['logTag'] ?? 'lab', $msg));
}

final class Router
{
    /** @var string[] */ private array $keys;
    /** @var string[] */ private array $hosts;
    /** @var array<int, PDO> */ private array $pdo = [];

    public int $modOld;
    public int $modNew;
    public int $migratedUpto = 0;
    public int $frozenLo = 0;
    public int $frozenHi = 0;
    public int $version = 0;

    private ?string $routeFile;
    private string $routeRaw = '';

    public function __construct(?string $routeFile = null)
    {
        $this->keys  = explode(',', getenv('SHARDS') ?: 'a');
        $this->hosts = explode(',', getenv('DB_HOSTS') ?: '127.0.0.1');
        if (count($this->keys) !== count($this->hosts)) fail('SHARDS と DB_HOSTS の数が合わない');
        $this->modOld = $this->modNew = count($this->keys);
        $this->routeFile = $routeFile ?: null;
        if ($this->routeFile !== null) {
            if (!$this->refresh()) fail("ルートファイルを読めない: {$this->routeFile}");
        } else {
            $this->loadFromMeta();
        }
    }

    /** lab_meta（シャード a）からルートを読む。古い prepare で作った世界（キーが無い）はシャード数で割る */
    public function loadFromMeta(): void
    {
        $m = self::readMeta($this->db(0));
        $n = $this->count();
        $this->modOld = (int)($m['shard_mod_old'] ?? $n);
        $this->modNew = (int)($m['shard_mod_new'] ?? $n);
        $this->migratedUpto = (int)($m['migrated_upto'] ?? 0);
        $this->frozenLo = $this->frozenHi = 0;
        if ($this->modOld < 1 || $this->modNew < 1 || max($this->modOld, $this->modNew) > $n) {
            fail("lab_meta のシャード数（{$this->modOld} → {$this->modNew}）が SHARDS（{$n} 個）と合わない");
        }
    }

    /** @return array<string, string> */
    public static function readMeta(PDO $db): array
    {
        return $db->query('SELECT k, v FROM lab_meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * ルートファイルを読み直す。読めた（または変わっていない）なら true。
     * 毎回中身ごと読む（100 バイト足らず）。inode や mtime で変更を見ると、inode の使い回しや秒単位の mtime で取りこぼす
     */
    public function refresh(): bool
    {
        if ($this->routeFile === null) return true;
        $raw = @file_get_contents($this->routeFile);
        if ($raw === false) return false;
        if ($raw === $this->routeRaw) return true;
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['version'], $j['mod_old'], $j['mod_new'])) return false;
        $this->modOld = (int)$j['mod_old'];
        $this->modNew = (int)$j['mod_new'];
        $this->migratedUpto = (int)($j['migrated_upto'] ?? 0);
        $this->frozenLo = (int)($j['frozen_lo'] ?? 0);
        $this->frozenHi = (int)($j['frozen_hi'] ?? 0);
        $this->version = (int)$j['version'];
        $this->routeRaw = $raw;
        return true;
    }

    /**
     * ルートファイルを書き換える（reshard.php 用）。途中まで書いたファイルを読まれないよう、別名で書いて rename する。
     * 失敗は例外にする（reshard.php が止めていた範囲を戻すなどの後始末をできるように）
     */
    public static function publish(string $file, array $route): void
    {
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, json_encode($route) . "\n") === false || !rename($tmp, $file)) {
            throw new RuntimeException("ルートファイルを書けない: $file");
        }
    }

    public function count(): int
    {
        return count($this->keys);
    }

    /** プレイヤーがいるシャードの番号（0 始まり） */
    public function shardOf(int $playerId): int
    {
        $mod = $playerId < $this->migratedUpto ? $this->modNew : $this->modOld;
        return ($playerId - 1) % $mod;
    }

    /** 移動中で書き込みを止めているプレイヤーか */
    public function frozen(int $playerId): bool
    {
        return $playerId >= $this->frozenLo && $playerId < $this->frozenHi;
    }

    public function name(int $shard): string
    {
        return strtoupper($this->keys[$shard]);
    }

    /** シャードへの接続。切れていたら（ネットワーク断・再起動の後）つなぎ直す */
    public function db(int $shard): PDO
    {
        if (!isset($this->pdo[$shard])) {
            [$host, $port] = array_pad(explode(':', $this->hosts[$shard]), 2, '3306');
            $key = strtoupper($this->keys[$shard]);
            $password = getenv("DB_PASSWORD_$key") ?: (getenv('DB_PASSWORD') ?: '');
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $host, $port, getenv('DB_NAME') ?: 'lab');
            $pdo = new PDO($dsn, getenv('DB_USER') ?: 'admin', $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            // ロック待ちは短めに（XA で固まった行に当たったとき、待ち続けずにエラーで分かるように）
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . (int)(getenv('LOCK_WAIT_TIMEOUT') ?: 5));
            $this->pdo[$shard] = $pdo;
        }
        return $this->pdo[$shard];
    }

    public function forget(int $shard): void
    {
        unset($this->pdo[$shard]);
    }
}
