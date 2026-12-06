<?php
/**
 * 再配置（リシャーディング）ツール（シナリオ5）。lab reshard から呼ぶ。
 *
 * 2シャード（player_id を % 2 で振り分け）の世界に3台目を足し、% 3 の規則に変えて、行き先が変わるプレイヤーと
 * その持ち物（アイテム）を新しいシャードへ移す。% 2 → % 3 では約2/3のプレイヤーが動く。
 * trade_log は移さない（トレードの記録は、書いたシャードに残しておけば照合に使える）。world_boss も動かない（A のまま）。
 *
 *   php reshard.php --plan                    移動量を数えるだけ（何も変えない）。剰余と一貫性ハッシュの比較も出す
 *   php reshard.php --init --route-file=F     いまの規則をルートファイルに書く（ワーカーを起動する前に）
 *   php reshard.php --method=M --route-file=F --ack-dir=D --workers=N [--batch=1000] [--chunk=5000]
 *
 * 移し方（--method）
 *   stop   全員の書き込みを止める → 全部コピー → 照合 → 元の行を消す → 規則を切り替えて再開。止まっていた時間を測る
 *   naive  書き込みを止めずに全部コピー → 規則を切り替える → 元の行を消す。コピーの後に元へ入った更新が消える
 *   online --batch 人ずつ（player_id の範囲ごと）に「止める → コピー → 照合 → 元を消す → 切り替え」を繰り返す。
 *          止まるのは、その範囲のプレイヤーが関わるトレードだけ。途中で止めても lab_meta の migrated_upto から再開できる
 *
 * 手順の各段階を標準エラーに時刻付きで出し、最後に集計を JSON で1行、標準出力に出す。
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

$opt = getopt('', ['plan', 'init', 'method:', 'route-file:', 'ack-dir:', 'workers:', 'batch:', 'chunk:', 'ack-timeout:']);
$method     = $opt['method'] ?? null;
$routeFile  = $opt['route-file'] ?? null;
$ackDir     = $opt['ack-dir'] ?? null;
$workers    = (int)($opt['workers'] ?? 0);
$batch      = (int)($opt['batch'] ?? 1000);    // online: 1回に止めて移す player_id の幅
$chunk      = (int)($opt['chunk'] ?? 5000);    // stop / naive: 1回にコピーする player_id の幅（メモリと1トランザクションの大きさ）
$ackTimeout = (float)($opt['ack-timeout'] ?? 30);
$logTag     = 'reshard';

if ($batch < 1 || $chunk < 1) fail('--batch と --chunk は 1 以上');

$router = new Router();                        // lab_meta から読む（この時点のルートファイルは見ない）
$shards = $router->count();
$meta   = Router::readMeta($router->db(0));
$rows   = (int)($meta['rows'] ?? 0);
if ($rows < 1) fail('lab_meta に rows が無い。先に lab prepare を実行する');
$from = $router->modOld;
$to   = $router->modNew === $router->modOld ? $shards : $router->modNew;   // 途中から再開するときは前回の行き先
$startAt = max(1, $router->migratedUpto);

// ------------------------------------------------------------ 移動量を数える（--plan）
if (isset($opt['plan'])) {
    plan($router, $rows, $from, $to);
    exit(0);
}

if ($routeFile === null) fail('--route-file が必要');

/** 現在の規則（$migrated より小さい player_id は移動済み）と止めている範囲をルートファイルに書く */
function publishRoute(int $migrated, int $frozenLo = 0, int $frozenHi = 0): int
{
    global $routeFile, $from, $to;
    // 版は続き番号にする（ワーカーは「この版以降を読んだ」を知らせてくるので、前の実行より大きくないと待てない）
    static $version = null;
    if ($version === null) {
        $old = is_file($routeFile) ? json_decode((string)file_get_contents($routeFile), true) : null;
        $version = (int)($old['version'] ?? 0);
    }
    $version++;
    Router::publish($routeFile, ['version' => $version, 'mod_old' => $from, 'mod_new' => $to,
        'migrated_upto' => $migrated, 'frozen_lo' => $frozenLo, 'frozen_hi' => $frozenHi]);
    return $version;
}

if (isset($opt['init'])) {
    // 再配置が終わった世界なら、そのまま（mod_old = mod_new）を書く
    publishRoute($router->migratedUpto);
    exit(0);
}

if (!in_array($method, ['stop', 'naive', 'online'], true)) fail('--method は stop / naive / online');
if ($to <= $from) fail("SHARDS は {$shards} 個で、いまの規則は % {$from}。足すシャードが無い（db スタックを shards に c を足して apply する）");
if ($router->migratedUpto > 0 && $method !== 'online') fail("前回の online が途中（migrated_upto={$router->migratedUpto}）。--method online で続きから再開する");
// 新しいシャードが空かを確かめるのは、まだ一度も始めていないときだけ（online の途中なら、コピー済みの分がある）
foreach ($router->modNew === $router->modOld ? range($from, $to - 1) : [] as $s) {
    if ((int)$router->db($s)->query('SELECT COUNT(*) FROM players')->fetchColumn() > 0) {
        fail("新しいシャード {$router->name($s)} に既にプレイヤーがいる。lab prepare --shards {$from} で作り直す");
    }
}

// ------------------------------------------------------------ 部品

/** プレイヤーの元のシャード / 新しいシャード */
function oldShard(int $p): int { global $from; return ($p - 1) % $from; }
function newShard(int $p): int { global $to; return ($p - 1) % $to; }

/** ワーカー全員が版 $v 以降の規則を読んだ（= 古い規則で走っているトレードが無くなった）のを待つ。待った秒数を返す */
function waitAcks(int $v): float
{
    global $ackDir, $workers, $ackTimeout;
    $t0 = microtime(true);
    if ($ackDir === null || $workers < 1) return 0.0;
    while (true) {
        $ok = 0;
        for ($w = 1; $w <= $workers; $w++) {
            $got = @file_get_contents("$ackDir/w$w");
            if ($got !== false && (int)$got >= $v) $ok++;
        }
        if ($ok === $workers) return microtime(true) - $t0;
        if (microtime(true) - $t0 > $ackTimeout) {
            throw new RuntimeException(sprintf('%.0f 秒待ってもワーカーが新しい規則を読まない（%d/%d 本）', $ackTimeout, $ok, $workers));
        }
        usleep(2_000);
    }
}

/**
 * 全シャードの lab_meta に規則を保存する（ワーカー以外 = lab check や次の lab trade はここを読む）。
 * シャードごとに1トランザクション。読む側が使うシャード a は最後に書く
 */
function saveMeta(Router $r, int $modOld, int $modNew, int $migrated): void
{
    global $shards;
    for ($s = $shards - 1; $s >= 0; $s--) {
        $db = $r->db($s);
        $db->beginTransaction();
        try {
            $st = $db->prepare('INSERT INTO lab_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
            foreach (['shard_mod_old' => $modOld, 'shard_mod_new' => $modNew, 'migrated_upto' => $migrated] as $k => $v) {
                $st->execute([$k, $v]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}

/**
 * ロック待ちタイムアウト（1205）・デッドロック（1213）なら少し待ってやり直す。naive では書き込みが続いているので、
 * コピーや削除がトレードとぶつかることがある（各関数は失敗時に ROLLBACK するので、丸ごとやり直してよい）
 */
function retrying(callable $fn): mixed
{
    for ($try = 1; ; $try++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0);
            if (!in_array($code, [1205, 1213], true) || $try >= 5) throw $e;
            logmsg("ロック待ち/デッドロック（$code）。やり直す（{$try} 回目）");
            usleep(100_000 * $try);
        }
    }
}

/**
 * 複数行 INSERT（1文 1000 行ずつ）。$upsert なら同じキーの行を上書きする（naive 用: 書き込みを止めずにコピーすると、
 * 先にコピーしたアイテムがトレードで別の移動プレイヤーに渡り、後の範囲でもう一度コピーされることがある）
 */
function bulkInsert(PDO $db, string $table, array $cols, array $rows, bool $upsert = false): void
{
    $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $dup = $upsert ? ' ON DUPLICATE KEY UPDATE ' . implode(',', array_map(fn($c) => "$c = VALUES($c)", array_slice($cols, 1))) : '';
    foreach (array_chunk($rows, 1000) as $part) {
        $db->prepare("INSERT INTO $table (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($part), $ph)) . $dup)
           ->execute(array_merge(...$part));
    }
}

/**
 * [lo, hi) のうち行き先が変わるプレイヤーとアイテムを、新しいシャードへコピーする。コピーした人数とアイテム数を返す。
 * 行き先にある同じ範囲の「移ってきた分」は先に消してから入れ直すので、何度やり直しても同じ結果になる
 */
function copyRange(Router $r, int $lo, int $hi): array
{
    return retrying(fn() => copyRangeOnce($r, $lo, $hi));
}

function copyRangeOnce(Router $r, int $lo, int $hi): array
{
    global $from, $to, $method;
    $upsert = $method === 'naive';
    $byDest = [];   // 行き先シャード => ['players' => [...], 'items' => [...]]
    for ($s = 0; $s < $from; $s++) {
        $db = $r->db($s);
        // players と items を同じ時点の内容で読む（naive では読む間も書き込みが続いている）
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $st = $db->prepare("SELECT player_id, exp, gold, updated_at FROM players
                            WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $to <> $s");
        $st->execute([$lo, $hi]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) $byDest[newShard((int)$row[0])]['players'][] = $row;
        $st = $db->prepare("SELECT item_uid, owner_id, item_type FROM items
                            WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $to <> $s");
        $st->execute([$lo, $hi]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) $byDest[newShard((int)$row[1])]['items'][] = $row;
        $db->exec('COMMIT');
    }
    $np = $ni = 0;
    foreach ($byDest as $d => $set) {
        $db = $r->db($d);
        $db->beginTransaction();
        try {
            // 前に途中まで入れた分（やり直し）を消す。行き先にもともといたプレイヤー（% from でもここ）は残す
            $db->prepare("DELETE FROM items WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $from <> $d")->execute([$lo, $hi]);
            $db->prepare("DELETE FROM players WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $from <> $d")->execute([$lo, $hi]);
            bulkInsert($db, 'players', ['player_id', 'exp', 'gold', 'updated_at'], $set['players'] ?? [], $upsert);
            bulkInsert($db, 'items', ['item_uid', 'owner_id', 'item_type'], $set['items'] ?? [], $upsert);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $np += count($set['players'] ?? []);
        $ni += count($set['items'] ?? []);
    }
    return [$np, $ni];
}

/**
 * [lo, hi) の移動分について、元と行き先の中身が一致するかを確かめる（人数・ゴールド合計・行の中身のチェックサム）。
 * 一致しない組み合わせ（元 → 行き先）の説明を返す。空なら一致
 */
function verifyRange(Router $r, int $lo, int $hi): array
{
    global $from, $to;
    $src = $dst = [];
    $pSql = 'COUNT(*), IFNULL(SUM(gold), 0), IFNULL(BIT_XOR(CRC32(CONCAT_WS(",", player_id, exp, gold))), 0)';
    $iSql = 'COUNT(*), IFNULL(BIT_XOR(CRC32(CONCAT_WS(",", item_uid, owner_id, item_type))), 0)';
    for ($s = 0; $s < $from; $s++) {
        foreach (["SELECT (player_id - 1) % $to, $pSql FROM players WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $to <> $s GROUP BY 1",
                  "SELECT (owner_id - 1) % $to, $iSql FROM items WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $to <> $s GROUP BY 1"] as $k => $sql) {
            $st = $r->db($s)->prepare($sql);
            $st->execute([$lo, $hi]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) $src["$s>{$row[0]}"][$k] = implode('/', array_slice($row, 1));
        }
    }
    for ($d = 0; $d < $to; $d++) {
        foreach (["SELECT (player_id - 1) % $from, $pSql FROM players WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $from <> $d GROUP BY 1",
                  "SELECT (owner_id - 1) % $from, $iSql FROM items WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $from <> $d GROUP BY 1"] as $k => $sql) {
            $st = $r->db($d)->prepare($sql);
            $st->execute([$lo, $hi]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) $dst["{$row[0]}>$d"][$k] = implode('/', array_slice($row, 1));
        }
    }
    $bad = [];
    foreach (array_unique(array_merge(array_keys($src), array_keys($dst))) as $pair) {
        for ($k = 0; $k < 2; $k++) {
            $none = $k === 0 ? '0/0/0' : '0/0';    // その組み合わせの行が1つも無い
            $a = $src[$pair][$k] ?? $none;
            $b = $dst[$pair][$k] ?? $none;
            if ($a !== $b) $bad[] = sprintf('%s %s: 元 %s / 行き先 %s', $pair, $k ? 'items' : 'players', $a, $b);
        }
    }
    return $bad;
}

/** コピーを取り消す: 行き先に入れた [lo, hi) の「移ってきた分」を消す（切り替える前に失敗したとき用） */
function undoCopy(Router $r, int $lo, int $hi): void
{
    global $from, $to;
    for ($d = 0; $d < $to; $d++) {
        $db = $r->db($d);
        $db->prepare("DELETE FROM items WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $from <> $d AND (owner_id - 1) % $to = $d")->execute([$lo, $hi]);
        $db->prepare("DELETE FROM players WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $from <> $d AND (player_id - 1) % $to = $d")->execute([$lo, $hi]);
    }
}

/** [lo, hi) のうち移動したプレイヤーとアイテムを、元のシャードから消す。消した行数を返す */
function deleteSource(Router $r, int $lo, int $hi): int
{
    return retrying(fn() => deleteSourceOnce($r, $lo, $hi));
}

function deleteSourceOnce(Router $r, int $lo, int $hi): int
{
    global $from, $to;
    $n = 0;
    for ($s = 0; $s < $from; $s++) {
        $db = $r->db($s);
        $db->beginTransaction();
        try {
            $st = $db->prepare("DELETE FROM items WHERE owner_id >= ? AND owner_id < ? AND (owner_id - 1) % $to <> $s");
            $st->execute([$lo, $hi]);
            $n += $st->rowCount();
            $st = $db->prepare("DELETE FROM players WHERE player_id >= ? AND player_id < ? AND (player_id - 1) % $to <> $s");
            $st->execute([$lo, $hi]);
            $n += $st->rowCount();
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    return $n;
}

/** 範囲を幅 $w ずつに区切って $fn(lo, hi) を呼ぶ */
function eachRange(int $lo, int $hi, int $w, callable $fn): void
{
    for ($a = $lo; $a < $hi; $a += $w) $fn($a, min($a + $w, $hi));
}

function event(string $what): void
{
    global $events, $t0;
    $events[] = ['t' => round(microtime(true) - $t0, 3), 'utc' => gmdate('Y-m-d\TH:i:s') . sprintf('.%03dZ', (int)(fmod(microtime(true), 1) * 1000)), 'event' => $what];
    logmsg($what);
}

// ------------------------------------------------------------ 本体
$end = $rows + 1;                 // 移す player_id の範囲は [1, rows]
$events = [];
$t0 = microtime(true);
$switched = false;                // stop / naive: 規則を切り替えたか（切り替える前の失敗なら元に戻せる）
$result = ['method' => $method, 'from' => $from, 'to' => $to, 'rows' => $rows, 'batch' => $method === 'online' ? $batch : null,
           'players_moved' => 0, 'items_moved' => 0, 'source_rows_deleted' => 0];

try {
    // 規則を lab_meta に残す（途中で落ちても、どこまで移したかが分かるように）
    saveMeta($router, $from, $to, $router->migratedUpto);

    if ($method === 'stop') {
        event('書き込み停止（全プレイヤー）');
        $v = publishRoute(0, 1, PHP_INT_MAX);
        $result['ack_wait_sec'] = round(waitAcks($v), 3);
        event(sprintf('全ワーカーが停止を確認（%.3f 秒）', $result['ack_wait_sec']));
        eachRange(1, $end, $chunk, function ($lo, $hi) use ($router, &$result) {
            [$p, $i] = copyRange($router, $lo, $hi);
            $result['players_moved'] += $p;
            $result['items_moved'] += $i;
        });
        event("コピー完了（プレイヤー {$result['players_moved']} 人、アイテム {$result['items_moved']} 個）");
        $bad = verifyRange($router, 1, $end);
        if ($bad) throw new RuntimeException('照合で不一致: ' . implode('; ', array_slice($bad, 0, 5)));
        event('照合 OK');
        // ここから新しいシャードが正。元の行は再開の前に消す（残っていると、アイテムが元のシャードへ戻ってくる
        // トレードの INSERT が古い行とぶつかる）
        saveMeta($router, $to, $to, 0);
        $switched = true;
        eachRange(1, $end, $chunk, function ($lo, $hi) use ($router, &$result) {
            $result['source_rows_deleted'] += deleteSource($router, $lo, $hi);
        });
        event("元のシャードから削除（{$result['source_rows_deleted']} 行）");
        publishRoute(PHP_INT_MAX);
        event('規則を切り替えて書き込み再開');
        $result['downtime_sec'] = round($events[count($events) - 1]['t'] - $events[0]['t'], 3);
    } elseif ($method === 'naive') {
        event('コピー開始（書き込みは止めない）');
        eachRange(1, $end, $chunk, function ($lo, $hi) use ($router, &$result) {
            [$p, $i] = copyRange($router, $lo, $hi);
            $result['players_moved'] += $p;
            $result['items_moved'] += $i;
        });
        event("コピー完了（プレイヤー {$result['players_moved']} 人、アイテム {$result['items_moved']} 個）");
        saveMeta($router, $to, $to, 0);
        publishRoute(PHP_INT_MAX);
        $switched = true;
        event('規則を切り替え');
        eachRange(1, $end, $chunk, function ($lo, $hi) use ($router, &$result) {
            $result['source_rows_deleted'] += deleteSource($router, $lo, $hi);
        });
        event("元のシャードから削除（{$result['source_rows_deleted']} 行）");
    } else {
        // online: 範囲ごとに止める → コピー → 照合 → 元を消す → 切り替え（再開）
        if ($startAt > 1) {
            // 前回、切り替えた後で落ちていたら、元に消し残しがある
            eachRange(1, $startAt, $chunk, function ($lo, $hi) use ($router, &$result) {
                $result['source_rows_deleted'] += deleteSource($router, $lo, $hi);
            });
            event("前回の続きから再開（player_id {$startAt} から。消し残し {$result['source_rows_deleted']} 行を削除）");
        }
        publishRoute($startAt > 1 ? $startAt : 0);
        event("開始（{$batch} 人ずつ）");
        $frozen = [];
        $batches = 0;
        for ($lo = $startAt; $lo < $end; $lo += $batch) {
            $hi = min($lo + $batch, $end);
            $f0 = microtime(true);
            $v = publishRoute($lo, $lo, $hi);
            try {
                waitAcks($v);
                [$p, $i] = copyRange($router, $lo, $hi);
                $bad = verifyRange($router, $lo, $hi);
                if ($bad) throw new RuntimeException("照合で不一致（player_id $lo 〜 " . ($hi - 1) . '）: ' . implode('; ', array_slice($bad, 0, 5)));
            } catch (Throwable $e) {
                // 止めていた範囲を元の規則のまま再開させる（元のシャードが正しいまま）。行き先に入れた分は消す
                try { undoCopy($router, $lo, $hi); } catch (Throwable $e2) { event('コピーの取り消しに失敗（再開すれば上書きされる）: ' . $e2->getMessage()); }
                publishRoute($lo);
                throw $e;
            }
            // ここからこの範囲は新しいシャードが正（落ちても lab_meta の migrated_upto から再開できる）。
            // 元の行を消してから再開させる。消すのに失敗したら止めたまま終わる（再開時に消し残しを片付ける）
            saveMeta($router, $from, $to, $hi);
            $result['source_rows_deleted'] += deleteSource($router, $lo, $hi);
            publishRoute($hi);
            $frozen[] = (microtime(true) - $f0) * 1000;
            $result['players_moved'] += $p;
            $result['items_moved'] += $i;
            $batches++;
            if ($batches % 10 === 0 || $hi === $end) {
                event(sprintf('player_id %d まで移動（%d 回目、プレイヤー計 %d 人）', $hi - 1, $batches, $result['players_moved']));
            }
        }
        saveMeta($router, $to, $to, 0);
        publishRoute(PHP_INT_MAX);
        event('全範囲の移動が完了。規則を % ' . $to . ' に確定');
        sort($frozen);
        $result['batches'] = $batches;
        $result['freeze_ms_avg'] = $frozen ? round(array_sum($frozen) / count($frozen), 1) : null;
        $result['freeze_ms_p99'] = $frozen ? round($frozen[(int)max(0, ceil(count($frozen) * 0.99) - 1)], 1) : null;
        $result['freeze_ms_max'] = $frozen ? round(end($frozen), 1) : null;
    }
    $result['ok'] = true;
} catch (Throwable $e) {
    event('中断: ' . $e->getMessage());
    $result['ok'] = false;
    $result['error'] = $e->getMessage();
    if ($method === 'stop' && $switched) {
        // 新しいシャードが正になった後の失敗（元の消し残しがあるかもしれない）。書き込みは新しい規則で再開させる
        publishRoute(PHP_INT_MAX);
        event('新しい規則で再開した。元のシャードの消し残しは lab check で確認する');
    } elseif ($method !== 'online' && !$switched) {
        // 切り替える前なら、元のシャードが正しいまま。行き先に入れた分を消して、元の規則で再開させる
        try {
            eachRange(1, $end, $chunk, fn($lo, $hi) => undoCopy($router, $lo, $hi));
            saveMeta($router, $from, $from, 0);
            event('コピーを取り消し、元の規則に戻した');
        } catch (Throwable $e2) {
            event('取り消しにも失敗: ' . $e2->getMessage());
        }
        publishRoute(0);
    }
}
$result['elapsed_sec'] = round(microtime(true) - $t0, 3);
$result['events'] = $events;
echo json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
exit($result['ok'] ? 0 : 1);

// ------------------------------------------------------------ 移動量（--plan）
function plan(Router $r, int $rows, int $from, int $to): void
{
    // 実際の行数（DB に聞く）
    printf("いまの規則: %% %d（SHARDS は %d 個）→ 新しい規則: %% %d、プレイヤー %d 人\n\n", $from, $r->count(), $to, $rows);
    printf("%-10s %-10s %12s %12s\n", '元', '行き先', 'プレイヤー', 'アイテム');
    $tp = $ti = 0;
    for ($s = 0; $s < $from; $s++) {
        $db = $r->db($s);
        $p = $db->query("SELECT (player_id - 1) % $to, COUNT(*) FROM players WHERE (player_id - 1) % $to <> $s GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
        $i = $db->query("SELECT (owner_id - 1) % $to, COUNT(*) FROM items WHERE (owner_id - 1) % $to <> $s GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($p as $d => $c) {
            printf("%-10s %-10s %12d %12d\n", $r->name($s), $r->name((int)$d), $c, $i[$d] ?? 0);
            $tp += $c;
            $ti += $i[$d] ?? 0;
        }
    }
    printf("%-10s %-10s %12d %12d\n\n", '合計', '', $tp, $ti);

    // 振り分け方による違い（計算だけ。player_id 1..rows で数える）
    $ring = fn(int $n) => buildRing($n);
    [$ringOld, $ringNew] = [$ring($from), $ring($to)];
    $mod = $range = $ch = 0;
    for ($p = 1; $p <= $rows; $p++) {
        if (($p - 1) % $from !== ($p - 1) % $to) $mod++;
        if (intdiv(($p - 1) * $from, $rows) !== intdiv(($p - 1) * $to, $rows)) $range++;   // 範囲を均等に切り直す
        if (ringLookup($ringOld, $p) !== ringLookup($ringNew, $p)) $ch++;
    }
    printf("振り分け方ごとの移動人数（%d → %d 台）\n", $from, $to);
    printf("  剰余（今回の方式） : %8d 人（%.1f%%）\n", $mod, 100 * $mod / $rows);
    printf("  範囲を均等に切り直す: %8d 人（%.1f%%）\n", $range, 100 * $range / $rows);
    printf("  一貫性ハッシュ     : %8d 人（%.1f%%。1台あたり仮想ノード 100 個）\n", $ch, 100 * $ch / $rows);
    printf("  理論上の最小       : %8d 人（%.1f%%。新しい台の取り分 1/%d だけ動かす）\n", intdiv($rows, $to), 100 / $to, $to);
}

/** 一貫性ハッシュのリング（1台あたり仮想ノード 100 個）。[hash => シャード番号] を hash 順に */
function buildRing(int $n): array
{
    $ring = [];
    for ($s = 0; $s < $n; $s++) {
        for ($v = 0; $v < 100; $v++) $ring[crc32("shard$s#$v")] = $s;
    }
    ksort($ring);
    return [array_keys($ring), array_values($ring)];
}

function ringLookup(array $ring, int $p): int
{
    [$keys, $vals] = $ring;
    $h = crc32("player$p");
    // h 以上で最初の点（二分探索）。無ければ先頭に戻る
    $lo = 0;
    $hi = count($keys);
    while ($lo < $hi) {
        $mid = ($lo + $hi) >> 1;
        if ($keys[$mid] < $h) $lo = $mid + 1; else $hi = $mid;
    }
    return $vals[$lo === count($keys) ? 0 : $lo];
}
