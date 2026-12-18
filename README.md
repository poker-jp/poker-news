# poker.jp ニュース（news.php）

[Google ニュース](https://news.google.com/)の検索 RSS から、キーワードごとの最新ニュースの見出しを集めて表示する、**PHP 1 ファイルだけ**のニュースページです。
[poker.jp](https://poker.jp/) のポーカーニュースとして作りました。キーワードを変えれば、どんなテーマのニュースページにも使えます。

> A single-file PHP page that collects Google News RSS headlines for your keywords, caches them without cron, and renders them as a news list. Released under MIT-0.

- **cron 不要**：ページが開かれたときに、キャッシュが古ければ最初の訪問者が更新します。
- **Google にやさしい**：閲覧者のアクセスごとには取りに行きません。問い合わせは「キーワード数 × 30 分に 1 回」までです。
- **失敗に強い**：取得に失敗しても前回の内容を出し続け、5 分後に再試行します。
- **CDN 向き**：セッションや Cookie を使わず、`Cache-Control` を出力するので Cloudflare などでそのままキャッシュできます。
- **依存なし**：Composer も DB も不要です。PHP の標準拡張だけで動きます。

## 動作要件

- PHP 7.4 以上（PHP 8.3 で動作確認）
- 拡張：`SimpleXML`、`mbstring`、`json`
- Google ニュースへ HTTPS で接続できること（`curl` 拡張があればそれを使い、なければ `allow_url_fopen` を使います）
- `news.php` と同じフォルダに書き込めること（書けない場合は OS の一時フォルダを使います）

## 設置

1. `news.php` をサイトの好きな場所に置きます（例：`/news/news.php`）。
2. ブラウザで開きます。最初のアクセスでフィードを取得するため、数秒かかることがあります。
3. 同じフォルダに `news-cache.json` と `news-cache.lock` ができれば成功です。

サイトのデザインに合わせるときは、`news.php` 内の次の箇所を編集します。

| 変えたいもの | 場所 |
|---|---|
| 色 | `<style>` 先頭の CSS 変数（`--bg`, `--panel`, `--ink`, `--gold` など） |
| パンくず・ファビコンのリンク | `../index.html`、`../favicon.ico` |
| タイトル・説明文 | `$pageTitle`、`$ogDesc` |
| ヘッダー・フッター | `<body>` 内。自サイトの共通パーツを `include` に置き換えても構いません |

## 設定

設定はファイル先頭の定数です。

| 定数 | 既定値 | 内容 |
|---|---|---|
| `FEEDS` | 3 キーワード | `表示名 => Google ニュースの検索語`。`OR`、`( )`、`-除外語`、`"完全一致"` が使えます |
| `NG_WORDS` | `['ポーカーフェイス']` | 見出しにこの語を含む記事を除外します |
| `CACHE_TTL` | `1800` | キャッシュの有効期間（秒） |
| `RETRY_WAIT` | `300` | 取得に失敗したあと、再試行するまでの待ち（秒） |
| `FETCH_TIMEOUT` | `6` | 1 回の取得の上限（秒） |
| `MAX_ITEMS` | `60` | 保存・表示する最大件数 |
| `MAX_AGE_DAYS` | `14` | これより古い記事は出しません |

```php
const FEEDS = [
    'ポーカー'           => 'ポーカー -ポーカーフェイス',
    'テキサスホールデム' => 'テキサスホールデム',
    'ポーカー大会'       => 'ポーカー (大会 OR トーナメント)',
];
```

- `FEEDS` の並び順が、絞り込みボタンの順序と URL の `?k=` の番号（0 始まり）になります。
  公開後に並べ替えると、共有済みの URL が指す先が変わるので、追加は末尾にしてください。
- キーワードを増やすと、Google への問い合わせも同じ数だけ増えます。
- 検索語には自動で `when:7d`（直近 7 日）が付きます。

### URL パラメータ

| 例 | 表示 |
|---|---|
| `news.php` | すべてのキーワード |
| `news.php?k=1` | 2 番目のキーワード（`FEEDS` の並び順）だけ |

範囲外や数字以外は「すべて」として扱います。

## 仕組み

```
訪問 ─▶ news-cache.json を読む
         ├─ 期限内 ───────────────▶ そのまま表示（Google には行かない）
         └─ 期限切れ
              ├─ ロックを取れた ──▶ 全キーワードを取得 → 重複除去 → 保存 → 表示
              │                      └ 失敗したら前回の内容を残し、5 分後に再試行
              └─ 他の人が更新中 ──▶ 待たずに古い内容を表示
```

- 更新の排他には `flock` を使い、キャッシュは一時ファイルに書いてから `rename` で置き換えます。書きかけのファイルが読まれることはありません。
- 1 つでもキーワードの取得に失敗したら、その回の更新は全体を取りやめます（一部のキーワードの記事だけが欠けるのを防ぐため）。
- 同じ見出しの記事は 1 件にまとめ、該当したキーワードをタグとして複数表示します。

## Cloudflare で使う

`news.php` は、取得できている間は次のヘッダーを返します。

```
Cache-Control: public, max-age=300, s-maxage=600, stale-while-revalidate=3600
```

ただし、Cloudflare は既定では HTML をキャッシュしません。次のキャッシュルールを追加してください。

- 条件：URI パスが `/news/` で始まる
- キャッシュの対象：**キャッシュ対象**（Cache eligibility: Eligible for cache）
- エッジ TTL：**オリジンのキャッシュ制御ヘッダーを使用**

ニュースが取得できていない間（初回失敗など）は `Cache-Control: no-store` を返すので、失敗した画面がキャッシュされることはありません。

## キャッシュファイルを公開しない

`news-cache.json` は見出しと媒体名だけで機密ではありませんが、直接開かれないようにしておくと安心です。

Apache（`.htaccess`）：

```apache
<FilesMatch "^news-cache\.(json|lock)">
  Require all denied
</FilesMatch>
```

nginx：

```nginx
location ~ /news-cache\.(json|lock)$ { deny all; }
```

## 注意事項

- **Google ニュースの RSS は公式 API ではありません。** 仕様変更や取得制限があり得ます。取得頻度を上げすぎず、利用にあたっては Google の利用規約を確認してください。安定性が必要な場合は、公式に提供されているニュース API への切り替えも検討してください。
- **記事リンクは Google のリダイレクト URL** です（`news.google.com/rss/articles/…`）。元記事の URL は取得できません。
- **表示するのは見出し・媒体名・日時・リンクだけ**です。記事の本文や画像は転載しません。記事の著作権は各媒体に帰属します。
- 見出しを並べただけのページは、検索エンジンから「薄いコンテンツ」と見なされることがあります。独自の解説や特集と組み合わせることをおすすめします。
- 外部から来る文字列はすべて HTML エスケープして出力し、リンクは `http(s)://` で始まるものだけを受け付けます。リンクには `rel="noopener nofollow"` を付けています。

## API ドキュメントの生成

ソースには [Doxygen](https://www.doxygen.nl/) 形式のコメントが付いています。

```sh
doxygen -g Doxyfile        # 設定ファイルを作る（初回のみ）
# Doxyfile を編集：INPUT = news.php / FILE_PATTERNS = *.php / EXTRACT_ALL = YES / OPTIMIZE_OUTPUT_FOR_C = NO
doxygen Doxyfile           # html/ に出力される
```

## 構成

```
news/
├── news.php        … 本体（取得・キャッシュ・表示のすべて）
├── README.md
├── LICENSE         … MIT-0
├── news-cache.json … 自動生成（Git に含めないでください）
└── news-cache.lock … 自動生成（同上）
```

GitHub に公開するときは、`.gitignore` に次の 2 行を入れてください。

```
news-cache.json
news-cache.lock
```

## ライセンス

[MIT No Attribution（MIT-0）](LICENSE)。著作権表示やライセンス文を残す義務もなく、自由に使用・改変・再配布できます。
