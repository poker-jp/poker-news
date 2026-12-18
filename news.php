<?php
/**
 * @file    news.php
 * @brief   ポーカーニュース：Google ニュースの見出しを自動収集して表示する単一ファイルのページ。
 *
 * @details
 * Google ニュースの検索 RSS をキーワードごとに取得し、重複を除いて新しい順に並べ、
 * サイトのデザイン（深緑の背景＋金色のアクセント）で一覧表示します。
 *
 * ### 設計方針
 * - **cron 不要**：ページが開かれたときに、キャッシュが古ければ「1人目の訪問者」が更新します。
 *   同時に来た他の訪問者は待たずに古いキャッシュを受け取ります（ファイルロックで排他）。
 * - **Google への負荷を最小化**：問い合わせは「キーワード数 × 更新間隔（既定 30 分）に 1 回」だけです。
 *   閲覧者のアクセスごとに Google へ取りに行くことはありません。
 * - **失敗に強い**：取得に失敗しても前回のキャッシュを表示し続け、短い待ち時間（既定 5 分）を置いて再試行します。
 * - **CDN と相性が良い**：セッションや Cookie を使わず、`Cache-Control` を出力するので Cloudflare 等でキャッシュできます。
 * - **依存なし**：PHP 標準の拡張（SimpleXML, mbstring, json、curl があれば curl）だけで動きます。
 *
 * ### 処理の流れ
 * 1. loadNews() がキャッシュ（`news-cache.json`）を読む。
 * 2. 有効期限内ならそのまま使う。切れていればロックを取り、collectItems() で全フィードを取得して書き直す。
 * 3. 取得できた `items` を `?k=` の指定で絞り込み、HTML を出力する。
 *
 * ### URL パラメータ
 * | 名前 | 内容 |
 * |------|------|
 * | `k`  | キーワードの番号（0 始まり、#FEEDS の並び順）。範囲外・数字以外は「すべて」。 |
 *
 * @note 見出し・媒体名・日時・リンクだけを表示し、記事本文は転載しません。記事の著作権は各媒体に帰属します。
 * @note Google ニュースの RSS は公式 API ではありません。仕様変更や取得制限があり得るため、頻度を上げすぎないでください。
 * @note 記事リンクは Google のリダイレクト URL（news.google.com/rss/articles/…）で、元記事の URL は取得できません。
 *
 * @author    poker.jp
 * @copyright Copyright (c) 2026 poker.jp
 * @license   MIT-0 (SPDX-License-Identifier: MIT-0)
 * @version   1.0
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');

// ■ ポーカーニュース（Google ニュースの見出しを自動収集して表示）
//   cron 不要：ページが開かれたとき、キャッシュが古ければ1人目の訪問者が更新する（他の同時アクセスは古いキャッシュを即表示）。
//   Google への問い合わせは「キーワード数 × 30分に1回」まで。取得に失敗しても前回の内容を表示し続ける。

/**
 * @brief Google ニュース検索 RSS のエンドポイント。
 * @note  ローカルテストでダミー RSS サーバへ向ける場合などにここを書き換えます。
 */
const FEED_BASE     = 'https://news.google.com/rss/search';

/**
 * @brief キャッシュの有効期間（秒）。この間は Google へ問い合わせません。
 * @note  短くしすぎると Google から制限される恐れがあります。15 分（900）未満は非推奨です。
 */
const CACHE_TTL     = 1800;  // 更新間隔（秒）

/**
 * @brief 取得に失敗したあと、再試行するまでの待ち時間（秒）。
 * @details 失敗が続いても訪問のたびに Google へ問い合わせないための歯止めです。
 */
const RETRY_WAIT    = 300;   // 取得失敗時の再試行までの待ち（秒）

/**
 * @brief 1 回の HTTP 取得にかける上限時間（秒）。
 * @details 更新を担当する訪問者の待ち時間の目安にもなります（最悪 FETCH_TIMEOUT × キーワード数。1 つ失敗した時点で打ち切ります）。
 */
const FETCH_TIMEOUT = 6;     // 1回の取得の上限（秒）

/** @brief 保存・表示する記事の最大件数（新しい順）。 */
const MAX_ITEMS     = 60;    // 表示・保存する最大件数

/** @brief この日数より古い記事は保存・表示しない。 */
const MAX_AGE_DAYS  = 14;    // これより古い記事は出さない

/**
 * @brief 収集するキーワードの一覧。「表示名 => Google ニュースの検索語」。
 *
 * @details
 * - 連想配列の並び順がそのまま絞り込みボタンの順序と `?k=` の番号になります（先頭が 0）。
 * - 検索語には Google 検索の演算子が使えます：`OR`、`( )`、`-除外語`、`"完全一致"`。
 *   `when:7d`（直近 7 日）は feedUrl() が自動で付けるので書かないでください。
 * - 並び順を変えたり途中に足したりすると、既に共有された `?k=` の URL が指す先が変わります。
 *   追加するときは末尾に足すのが安全です。
 * - キーワードを増やすと Google への問い合わせも同じ数だけ増えます。
 *
 * @var array<string,string>
 */
const FEEDS = [
    'ポーカー'           => 'ポーカー -ポーカーフェイス',
    'テキサスホールデム' => 'テキサスホールデム',
    'ポーカー大会'       => 'ポーカー (大会 OR トーナメント)',
];

/**
 * @brief 見出しにこの語を含む記事を除外する語のリスト（部分一致）。
 * @details 検索語側の `-除外語` で落としきれないノイズ（「ポーカーフェイス」など）を取り除きます。
 * @var string[]
 */
const NG_WORDS = ['ポーカーフェイス'];

/**
 * @brief キャッシュ JSON を置くディレクトリ。
 * @details このファイルと同じディレクトリに書き込めればそこへ、書けなければ OS の一時ディレクトリへ置きます。
 * @var string
 */
$cacheDir  = is_writable(__DIR__) ? __DIR__ : sys_get_temp_dir();

/**
 * @brief キャッシュ JSON のパス（`news-cache.json`）。
 * @details 形式は `{"items":[…],"fetched_at":<UNIX 秒>,"next_try":<UNIX 秒>}`。
 *          `items` の各要素は parseFeed() の戻り値に、キーワード名の配列 `tags` を加えたものです。
 * @var string
 * @see loadNews()
 */
$cacheFile = $cacheDir . '/news-cache.json';

/**
 * @brief 更新の排他制御に使うロックファイルのパス（`news-cache.lock`）。
 * @var string
 */
$lockFile  = $cacheDir . '/news-cache.lock';

/**
 * @brief URL の内容を GET で取得する。
 *
 * @details
 * curl 拡張があれば curl、なければ `file_get_contents()` を使います。
 * どちらも接続 4 秒・全体 #FETCH_TIMEOUT 秒でタイムアウトし、リダイレクトは最大 3 回までです（curl 利用時）。
 *
 * @param  string $url 取得する URL（http または https）。
 * @return string|null 取得できた本文。通信エラー・タイムアウト・HTTP 200 以外のときは null。
 *
 * @note curl 拡張がなく `allow_url_fopen` も無効な環境では常に null を返します。
 * @see  collectItems()
 */
function httpGet(string $url): ?string {
    $ua = 'poker.jp-news/1.0 (+https://poker.jp/)';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => FETCH_TIMEOUT,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_ENCODING       => '',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body !== false && $code === 200) ? (string)$body : null;
    }
    $ctx  = stream_context_create(['http' => ['timeout' => FETCH_TIMEOUT, 'header' => "User-Agent: {$ua}\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

/**
 * @brief 検索語から Google ニュース RSS の URL を組み立てる。
 *
 * @details
 * 検索語の末尾に `when:7d`（直近 7 日）を付け、日本語・日本向け（`hl=ja`, `gl=JP`, `ceid=JP:ja`）で
 * 問い合わせます。クエリ文字列は RFC 3986 でエンコードします。
 *
 * @code
 * feedUrl('ポーカー -ポーカーフェイス');
 * // => https://news.google.com/rss/search?q=%E3%83%9D...%20when%3A7d&hl=ja&gl=JP&ceid=JP%3Aja
 * @endcode
 *
 * @param  string $query Google 検索演算子を含められる検索語（#FEEDS の値）。
 * @return string 取得先 URL。
 */
function feedUrl(string $query): string {
    return FEED_BASE . '?' . http_build_query([
        'q' => $query . ' when:7d', 'hl' => 'ja', 'gl' => 'JP', 'ceid' => 'JP:ja',
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * @brief RSS 2.0 の XML 文字列を記事の配列に変換する。
 *
 * @details
 * - 外部エンティティやネットワークアクセスは無効（`LIBXML_NONET`）で、XML の構文エラーは画面に出さず握りつぶします。
 * - `title` / `link` / `pubDate` のいずれかが欠けている、`pubDate` を解釈できない、
 *   リンクが `http(s)://` で始まらない項目は捨てます（`javascript:` などの混入を防ぐ）。
 * - Google の見出しは末尾に「 - 媒体名」が付くため、これを取り除いて媒体名を別項目にします。
 *   `<source>` 要素があればその値を、なければ見出し末尾の「 - 媒体名」（40 文字以内）を媒体名とみなします。
 * - 記事の説明文（`<description>`）は使いません。
 *
 * 戻り値の各要素：
 * | キー | 型 | 内容 |
 * |------|----|------|
 * | `title`  | string | 媒体名を除いた見出し（生の文字列。出力時に HTML エスケープする）。 |
 * | `link`   | string | 記事の URL（`http(s)://` で始まることを保証）。 |
 * | `source` | string | 媒体名。分からなければ空文字。 |
 * | `ts`     | int    | 公開日時（UNIX 秒）。 |
 *
 * @param  string $xml RSS の XML 本文。
 * @return array<int,array{title:string,link:string,source:string,ts:int}> 記事の配列。パースに失敗したら空配列。
 * @see collectItems()
 */
function parseFeed(string $xml): array {
    $prev = libxml_use_internal_errors(true);
    $rss  = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($rss === false || !isset($rss->channel->item)) {
        return [];
    }
    $out = [];
    foreach ($rss->channel->item as $it) {
        $title  = trim((string)$it->title);
        $link   = trim((string)$it->link);
        $ts     = strtotime((string)$it->pubDate);
        $source = trim((string)$it->source);
        if ($title === '' || $ts === false || preg_match('#^https?://#i', $link) !== 1) {
            continue;
        }
        // Google の見出しは末尾に「 - 媒体名」が付く。重複表示を避けて取り除く。
        if ($source !== '') {
            $suffix = ' - ' . $source;
            if (substr($title, -strlen($suffix)) === $suffix) {
                $title = substr($title, 0, -strlen($suffix));
            }
        } elseif (preg_match('/^(.+) - ([^-]{1,40})$/u', $title, $m) === 1) {
            $title  = $m[1];
            $source = $m[2];
        }
        $out[] = ['title' => $title, 'link' => $link, 'source' => $source, 'ts' => $ts];
    }
    return $out;
}

/**
 * @brief キャッシュ JSON を読み込む。
 *
 * @param  string $file キャッシュファイルのパス。
 * @return array|null 読めて、かつ `items` が配列なら連想配列。ファイルがない・読めない・壊れている場合は null。
 * @see writeCache()
 */
function readCache(string $file): ?array {
    $raw = is_readable($file) ? file_get_contents($file) : false;
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return (is_array($data) && is_array($data['items'] ?? null)) ? $data : null;
}

/**
 * @brief キャッシュ JSON を安全に書き込む。
 *
 * @details
 * 一時ファイルへ書いてから `rename()` で置き換えます（同一ディレクトリ内の rename は原子的）。
 * 読み出し側が書きかけのファイルを見ることはありません。書き込みに失敗しても例外は出さず、何もしません
 * （そのときは次回のアクセスで再度取得を試みます）。
 *
 * @param string $file 保存先のパス。
 * @param array  $data 保存するデータ（`items`, `fetched_at`, `next_try`）。
 * @return void
 * @see readCache()
 */
function writeCache(string $file, array $data): void {
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
        @rename($tmp, $file);
    }
    @unlink($tmp);
}

/**
 * @brief 全キーワードのフィードを取得し、重複を除いて新しい順に並べた記事の配列を返す。
 *
 * @details
 * #FEEDS の順にフィードを取得します。各記事について次の処理をします。
 * 1. 見出しに #NG_WORDS のいずれかを含むものは捨てる。
 * 2. #MAX_AGE_DAYS 日より古いものは捨てる。
 * 3. 見出しから空白・括弧類を取り除いた文字列を小文字化して「重複判定キー」にし、同じキーの記事は 1 件にまとめる。
 *    後から出てきた重複はキーワード名だけを `tags` に追加する（同じ記事が複数キーワードに該当した場合）。
 * 4. 全体を公開日時の新しい順に並べ、先頭から #MAX_ITEMS 件を返す。
 *
 * @return array<int,array{title:string,link:string,source:string,ts:int,tags:string[]}>|null
 *         記事の配列。**1 つでもフィードの取得に失敗したら null**（一部だけ更新して記事が欠けるのを防ぐため、
 *         呼び出し側は前回のキャッシュを使い続ける）。
 * @see parseFeed()
 * @see loadNews()
 */
function collectItems(): ?array {
    $byKey = [];
    foreach (array_keys(FEEDS) as $label) {
        $xml = httpGet(feedUrl(FEEDS[$label]));
        if ($xml === null) {
            return null;
        }
        foreach (parseFeed($xml) as $it) {
            foreach (NG_WORDS as $ng) {
                if (mb_strpos($it['title'], $ng) !== false) {
                    continue 2;
                }
            }
            if ($it['ts'] < time() - MAX_AGE_DAYS * 86400) {
                continue;
            }
            $key = mb_strtolower(preg_replace('/[\s「」『』【】\[\]（）()]+/u', '', $it['title']) ?? $it['title']);
            if (isset($byKey[$key])) {
                if (!in_array($label, $byKey[$key]['tags'], true)) {
                    $byKey[$key]['tags'][] = $label;
                }
                continue;
            }
            $it['tags']   = [$label];
            $byKey[$key]  = $it;
        }
    }
    $items = array_values($byKey);
    usort($items, static fn(array $a, array $b): int => $b['ts'] <=> $a['ts']);
    return array_slice($items, 0, MAX_ITEMS);
}

/**
 * @brief 表示用のニュースデータを返す。キャッシュが古ければ（1 人だけ）更新する。
 *
 * @details
 * 動作は次のとおりです。
 * | 状況 | 動作 |
 * |------|------|
 * | キャッシュが有効期限内（`next_try` 未到来） | そのまま返す。Google には問い合わせない。 |
 * | 期限切れで、ロックを取れた | collectItems() で取得して更新し、書き込んで返す。 |
 * | 期限切れだが、他の訪問者が更新中（ロック取得不可） | 待たずに古いキャッシュを返す。 |
 * | 取得に失敗した | 前回の `items` を残したまま `next_try` を #RETRY_WAIT 秒後にして返す。 |
 * | キャッシュも取得結果もない | 空のデータ（`items` が空）を返す。 |
 *
 * ロック取得後にもう一度キャッシュを読み直すのは、ロック待ちの間に別の訪問者が更新を終えている場合に
 * 二重に取得しないためです。
 *
 * @param  string $cacheFile キャッシュ JSON のパス。
 * @param  string $lockFile  排他制御用のロックファイルのパス。
 * @return array{items:array,fetched_at:int,next_try:int} ニュースデータ。
 *         `fetched_at` は最後に取得に成功した時刻（UNIX 秒、未取得なら 0）、
 *         `next_try` は次に更新を試みてよい時刻（UNIX 秒）。
 *
 * @note ロックファイルを作れない（ディレクトリに書き込めない）場合、更新はできず、あるキャッシュまたは空を返し続けます。
 *       その場合は #$cacheDir の書き込み権限を確認してください。
 * @see collectItems()
 * @see readCache()
 * @see writeCache()
 */
function loadNews(string $cacheFile, string $lockFile): array {
    $cache = readCache($cacheFile);
    $empty = ['items' => [], 'fetched_at' => 0, 'next_try' => 0];
    if ($cache !== null && time() < (int)($cache['next_try'] ?? 0)) {
        return $cache;
    }
    $lock = @fopen($lockFile, 'c');
    if ($lock === false) {
        return $cache ?? $empty;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {   // 他の訪問者が更新中：待たずに古い内容を表示
        fclose($lock);
        return $cache ?? $empty;
    }
    $cache = readCache($cacheFile);            // ロック取得までの間に更新済みかもしれない
    if ($cache !== null && time() < (int)($cache['next_try'] ?? 0)) {
        flock($lock, LOCK_UN);
        fclose($lock);
        return $cache;
    }
    $items = collectItems();
    if ($items === null) {
        $new = ($cache ?? $empty);
        $new['next_try'] = time() + RETRY_WAIT;
    } else {
        $new = ['items' => $items, 'fetched_at' => time(), 'next_try' => time() + CACHE_TTL];
    }
    writeCache($cacheFile, $new);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $new;
}

/**
 * @brief 表示するニュースデータ（キャッシュ、または更新直後の内容）。
 * @var array{items:array,fetched_at:int,next_try:int}
 * @see loadNews()
 */
$news   = loadNews($cacheFile, $lockFile);

/**
 * @brief キーワードの表示名の一覧（#FEEDS のキー、定義順）。絞り込みボタンの並びと `?k=` の番号に対応する。
 * @var string[]
 */
$labels = array_keys(FEEDS);

// 絞り込み（?k=0,1,2…）。範囲外・数字以外は「すべて」
/**
 * @brief `?k=` で指定された生の値（未指定なら null）。
 * @var mixed
 */
$rawK    = $_GET['k'] ?? null;

/**
 * @brief 絞り込み対象のキーワード番号。「すべて」なら null。
 * @details 1〜2 桁の数字で、かつ #$labels の範囲内のときだけ有効にします（それ以外は「すべて」扱い）。
 * @var int|null
 */
$k       = (is_string($rawK) && preg_match('/^\d{1,2}$/', $rawK) === 1 && (int)$rawK < count($labels)) ? (int)$rawK : null;

/**
 * @brief 画面に出す記事。`$k` が指定されていれば、そのキーワードのタグを持つ記事だけに絞る。
 * @var array<int,array{title:string,link:string,source:string,ts:int,tags:string[]}>
 */
$items   = $news['items'];
if ($k !== null) {
    $items = array_values(array_filter($items, static fn(array $it): bool => in_array($labels[$k], $it['tags'], true)));
}

/** @brief HTTPS で配信されているか（プロキシの `X-Forwarded-Proto` も考慮。Cloudflare 経由でも判定できる）。 @var bool */
$isHttps  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
/** @brief URL のスキーム（`https` または `http`）。 @var string */
$scheme   = $isHttps ? 'https' : 'http';
/** @brief リクエストのホスト名（canonical / OGP の URL 生成用）。 @var string */
$host     = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
/** @brief クエリ文字列を除いたリクエストのパス。 @var string */
$pathOnly = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
/** @brief このページの正規 URL（絞り込み中は `?k=` 付き）。canonical と OGP に使う。 @var string */
$pageUrl  = "{$scheme}://{$host}{$pathOnly}" . ($k !== null ? "?k={$k}" : '');
/** @brief `<title>` と OGP のタイトル。 @var string */
$pageTitle = ($k !== null ? "{$labels[$k]}のニュース" : 'ポーカーニュース') . ' | poker.jp';
/** @brief `meta description` と OGP の説明文。 @var string */
$ogDesc    = 'ポーカー、テキサスホールデム、大会に関する最新ニュースの見出しを自動で集めています。';

/**
 * @brief HTML 出力用のエスケープ関数（`htmlspecialchars` の短縮、UTF-8、引用符も変換）。
 * @details 記事の見出し・媒体名・URL など外部から来る文字列は、必ずこの関数を通して出力します。
 * @var callable(string):string
 */
$h         = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

// 取得できている間は Cloudflare にもキャッシュさせる。空のとき（初回失敗など）はキャッシュさせない。
// （セッションや Cookie を使わないので、CDN にそのままキャッシュできる）
header('Content-Type: text/html; charset=utf-8');
header(empty($news['items'])
    ? 'Cache-Control: no-store'
    : 'Cache-Control: public, max-age=300, s-maxage=600, stale-while-revalidate=3600');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<!-- Copyright (c) 2026 poker.jp -->
<!-- SPDX-License-Identifier: MIT-0 -->
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="../favicon.ico" sizes="any">
<title><?= $h($pageTitle) ?></title>
<meta name="description" content="<?= $h($ogDesc) ?>">
<link rel="canonical" href="<?= $h($pageUrl) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $h($pageTitle) ?>">
<meta property="og:description" content="<?= $h($ogDesc) ?>">
<meta property="og:url" content="<?= $h($pageUrl) ?>">
<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="<?= $h($pageTitle) ?>">
<meta name="twitter:description" content="<?= $h($ogDesc) ?>">
<script type="application/ld+json">{"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"poker.jp","item":"https://poker.jp/"},{"@type":"ListItem","position":2,"name":"ポーカーニュース","item":"https://poker.jp/news/news.php"}]}</script>
<style>
:root{--bg:#0f3b2e;--panel:#0a2a20;--ink:#f4efdf;--mute:#9fb8a9;--gold:#e0b659;--line:#2c5a49;--ok:#2ecc71;--warn:#e06c6c}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:"Hiragino Kaku Gothic ProN","Yu Gothic UI","Noto Sans JP",system-ui,sans-serif;line-height:1.6}
main{max-width:680px;margin:0 auto;padding:max(20px,env(safe-area-inset-top)) 16px 48px;display:flex;flex-direction:column;gap:18px}
h1{font-size:22px;margin:0}
.lead{color:var(--mute);margin:4px 0 0;font-size:13px}
section{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:16px}
h2{font-size:15px;color:var(--gold);margin:0 0 10px;font-weight:700}
.nav-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.nav-btn{display:inline-block;text-decoration:none;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 14px;font-size:13px}
.nav-btn.active{background:var(--gold);color:#14261f;border-color:var(--gold);font-weight:700}
.nav-btn:hover,.nav-btn:focus-visible{outline:2px solid var(--gold);outline-offset:1px}
.n-list{list-style:none;margin:14px 0 0;padding:0}
.n-item{background:var(--bg);border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin-bottom:10px}
.n-item:last-child{margin-bottom:0}
.n-title{color:var(--ink);font-weight:700;font-size:15px;text-decoration:none;line-height:1.5}
.n-title:hover,.n-title:focus-visible{color:var(--gold);text-decoration:underline}
.n-meta{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:center;margin-top:6px;font-size:12px;color:var(--mute)}
.n-tag{color:var(--gold);border:1px solid var(--line);border-radius:999px;padding:0 8px;font-size:11px}
.res-ng{color:var(--warn);font-weight:700;margin:0}
.note{font-size:12px;color:var(--mute)}
.pj-bc ol{display:flex;flex-wrap:wrap;margin:0;padding:0;list-style:none;font-size:14px;line-height:1.5;color:var(--mute)}
.pj-bc li{margin:0}
.pj-bc li+li::before{content:"›";margin:0 8px}
.pj-bc a{color:inherit;text-decoration:none}
.pj-bc a:hover,.pj-bc a:focus-visible{color:var(--gold)}
.pj-bc{max-width:680px;margin:0 auto;padding:max(8px,env(safe-area-inset-top)) 16px 0}
</style>
</head>
<body>
<div class="pj-bc" role="navigation" aria-label="パンくずリスト"><ol><li><a href="../index.html">♠ poker.jp</a></li><li aria-current="page">ポーカーニュース</li></ol></div>
<main>
<header>
  <h1>ポーカーニュース</h1>
  <p class="lead">ポーカー関連の最新ニュースの見出しを自動で集めています。リンク先は各媒体の記事です。</p>
</header>

<section>
  <h2>最新ニュース</h2>
  <div class="nav-row">
    <a class="nav-btn <?= $k === null ? 'active' : '' ?>" href="<?= $h($pathOnly) ?>">すべて</a>
    <?php foreach ($labels as $i => $label): ?>
      <a class="nav-btn <?= $k === $i ? 'active' : '' ?>" href="?k=<?= $i ?>"><?= $h($label) ?></a>
    <?php endforeach; ?>
  </div>

  <?php if (empty($items)): ?>
    <p class="res-ng" style="margin-top:14px"><?= empty($news['items']) ? 'ニュースを取得できませんでした。しばらくしてからもう一度お試しください。' : 'このキーワードの記事は今のところありません。' ?></p>
  <?php else: ?>
    <ul class="n-list">
      <?php foreach ($items as $it): ?>
        <li class="n-item">
          <a class="n-title" href="<?= $h($it['link']) ?>" target="_blank" rel="noopener nofollow"><?= $h($it['title']) ?></a>
          <div class="n-meta">
            <?php if ($it['source'] !== ''): ?><span><?= $h($it['source']) ?></span><?php endif; ?>
            <time datetime="<?= $h(date('c', (int)$it['ts'])) ?>"><?= $h(date('Y/m/d H:i', (int)$it['ts'])) ?></time>
            <?php foreach ($it['tags'] as $tag): ?><span class="n-tag"><?= $h($tag) ?></span><?php endforeach; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<p class="note">
  見出しは Google ニュースから自動で取得しています。記事の著作権は各媒体に帰属します。
  <?php if (!empty($news['fetched_at'])): ?>最終更新：<?= $h(date('Y/m/d H:i', (int)$news['fetched_at'])) ?><?php endif; ?>
</p>
<p class="note">© 2026 poker.jp（MIT-0）</p>
</main>
</body>
</html>
