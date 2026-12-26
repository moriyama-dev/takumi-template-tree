[English](README.md) | 日本語

# Takumi Template Tree

**いま見ているページを、どのファイルが作ったのかを、木の形で見せる WordPress プラグインです。WordPress が選んだテンプレート、そこから読み込まれたテンプレートパーツ、`include` や `require` で読み込まれたファイルを全部並べます。今回は読み込まれなかったファイルも、読み込まれなかった理由（条件）と一緒に出します。**

[問題を報告](https://github.com/moriyama-dev/takumi-template-tree/issues/new?labels=bug) · [要望を伝える](https://github.com/moriyama-dev/takumi-template-tree/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-template-tree/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.3%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

![投稿ページの下にパネルを開いたところ。左に single.php、その右に読み込まれたファイル、右端に選んだファイルの詳細](docs/map.png)

---

## 作った理由

ほかの人が作った WordPress サイトを触るとき、最初に知りたいのは「このページを直すには、どのファイルを編集すればいいのか」です。テンプレートの名前が分かれば、答えの半分は出ます。残りの半分は、そのテンプレートの中にあります。テンプレートが `get_header()` を呼び、ヘッダーがテンプレートパーツを読み込み、そのパーツが `inc/` のファイルを include する。しかも、サイドバーが有効なときだけ。こうした構造は、外からは見えません。

ファイル名を並べただけの一覧でも、答えは出ません。一覧から分かるのは「`nav.php` が読み込まれた」ことまでです。`header.php` の 9 行目から読み込まれたこと、`footer.php` からも読み込まれていること、`is_active_sidebar()` が false だったので `sidebar.php` がこのページに無いことは、分かりません。

Takumi Template Tree は、この構造をそのまま図にします。管理バーにテンプレートの名前が出て、クリックすると、ページの下にパネルが開いて全体の木が見えます。

> 画面の表示は、今は英語だけです。日本語の表示は、WordPress.org に掲載されたあとに用意します。この説明では、画面に出る言葉を英語のまま書いています。

## 木に出るもの

| | |
|---|---|
| **WordPress が選んだテンプレート** | 選ぶ前に探した名前（`single-post-hello-world.php` › `single-post.php` › `single.php`）と、このページで true になっている条件分岐タグも出します。 |
| **テンプレートパーツ** | `get_header()`、`get_footer()`、`get_sidebar()`、`get_template_part()`、`comments_template()`、`get_search_form()`、`locate_template()`、`load_template()`。 |
| **`include` と `require`** | 何段になっていても、その文が書いてあるファイルの下に置きます。 |
| **今回は読み込まれなかったファイル** | `if ( is_active_sidebar( 'side' ) )` の中にあるパーツや、`have_posts()` の `else` 側にあるパーツは、点線の枠で、読み込まれなかった理由（条件）と一緒に出します。 |
| **何も見つからなかった呼び出し** | 存在しないファイルを `get_template_part()` で呼んでも、ページの上では何も起きません。木の中では赤で出ます。 |
| **回数** | ループの中で 3 回読み込まれたパーツには `×3` が付きます。 |
| **親テーマと子テーマ** | 色を分けてあるので、どちらのファイルかがすぐ分かります。 |
| **プラグインのテンプレート** | WooCommerce が読み込むテンプレートなど。テーマの代わりにプラグインが出したメインのテンプレートも出ます。 |
| **ブロックテーマ** | ブロックテンプレート、テンプレートパーツ、パターン、各パターンの元になっている PHP ファイル。サイトエディターで編集されてデータベースから読み込まれているパーツも見分けます。 |
| **テーマの準備（Theme setup）** | `functions.php` と、そこから読み込まれるファイルは、別の欄にまとめます。 |

### ファイルごとに分かること

ファイルを選ぶと、パネルの右側に次のことが出ます。

- パス（コピーするボタン付き）
- どのテーマ・プラグインのファイルか
- どのファイルの何行目から読み込まれたか
- ソースに書いてあるとおりの呼び出し（例: `get_template_part( 'template-parts/content', get_post_type() )`）
- その呼び出しを囲んでいる条件やループと、それが入っている関数
- 2 か所以上から読み込まれているときは、その全部

フックに関数をつないでページを組み立てるテーマは多くあります。テンプレートは `do_action()` を実行するだけで、`get_template_part()` を呼ぶのは別のファイルにある関数、という作りです。WordPress に分かるのは「どのテンプレートを実行中だったか」までで、そのテンプレートのソースを見ても呼び出しは見つかりません。その場合は、呼び出しが書いてある場所を出します（例: *Call found in `inc/template-tags.php`, line 4, Inside `mytheme_post_badge()`*）。

### 2 つの見方

**Map** は、どのファイルがどのファイルを読み込むかを、左から右へ描きます。**Folders** は、同じファイルを、ディスク上の置き場所ごとに、ファイルマネージャーのように並べます。どちらも、ファイル名で絞り込めます。

![同じページを Folders で見たところ](docs/folders.png)

パネルは高さを変えられ、キーボードだけでも操作できます。OS がダークモードならダークの配色になり、右から左へ書く言語では左右が入れ替わります。

![ブロックテーマを、ダークモードで見たところ](docs/block-theme-dark.png)

## サイトの邪魔をしない

サイトを調べるための道具が、サイトの動きを変えてはいけません。

- **訪問者には何も起きません。** プラグインのメインのファイルは、関数を 1 つフックにつなぐだけです。木を見る権限が無い人のときは、その関数がすぐに終わります。プラグインのほかのファイルは読み込まれず、記録も出力もしません。
- **選んだ人だけに出します。** 最初は、テーマを変えられる人（`edit_theme_options` の権限がある人。既定では管理者）だけです。管理者は、**設定 → Takumi Template Tree** で、ほかの権限グループも選べます。
- **開くまで作りません。** ページにはデータ（JSON）だけを載せ、パネルは開いたときに組み立てます。パネルは Shadow DOM の中にあるので、テーマの CSS でパネルが崩れることも、パネルの CSS でテーマが崩れることもありません。
- **ソースは読むだけで、実行しません。** 行番号、条件、読み込まれなかったファイルは、テーマの PHP ファイルを PHP 自身のトークナイザーで読んで調べます。
- **読むのに時間の上限があります。** 1 ページにつき 15 ミリ秒で打ち切ります。読み込まれたファイルは、打ち切っても全部木に出ます。欠けるのは行番号や条件で、欠けたことはパネルに出ます。
- **設定は 1 つだけ。テーブルなし、外部との通信なし。**

管理者が見たときに、木を作るのにかかる時間です（開発用のマシン、WordPress 7.2、PHP 8.3、Docker）。

| テーマ | ページ | テーマから読み込まれたファイル | 時間 |
|---|---|---|---|
| Twenty Twenty-Five（ブロックテーマ） | ブログ | 8 | 1 ms |
| Twenty Twenty-One | 投稿 | 20 | 2 ms |
| Storefront | ブログ | 13 | 2 ms |
| Astra | ブログ | 約 250 | 4 ms |

いま見ているページでかかった時間は、パネルの右下に出ます。

Astra ほど大きなテーマは、15 ミリ秒では読み切れません。そこで、テーマから 60 個以上のファイルを読み込むページでは、読んだ結果を transient 1 つに覚えておき、同じファイルを毎回読み直さないようにしています。覚えた結果を使うのは、ファイルの更新日時とサイズが変わっていないあいだだけです。こうしたテーマでは、最初の 2 回の表示だけ時間がかかり（上の計測では、保存も含めて 1 回 33〜41 ms）、3 回目からは表の 4 ms になります。小さなテーマは毎回読み直します。覚えた結果を取り出すより、読み直すほうが速いからです。小さなテーマでは何も保存しません。

## 仕組み

木は、3 つの情報を合わせて作ります。どれも、ページの動きを変えません。

1. **ページを組み立てる途中で WordPress が知らせてくること。** メインのテンプレートは `template_include` で分かります。`load_template()` の前後のアクション（`wp_before_load_template`、`wp_after_load_template`）で、テンプレートパーツと、その入れ子の関係が分かります。ブロックテーマでは、ブロックを描くときのフィルターで、テンプレートパーツとパターンが分かります。
2. **PHP が持っている「読み込んだファイルの一覧」。** WordPress が何かを知らせてくるたびに、この一覧を見ます。前に見たときから増えたファイルは、そのとき実行中だったものが include したファイルです。PHP は「どのファイルがどのファイルを include したか」を教えてくれませんが、この方法で、ただの `include` にも木の中の場所が決まります。
3. **関係するファイルのソース。** `token_get_all()` を使った読み取り処理が、`include`、`require`、テンプレートを読み込む関数の呼び出しを全部見つけ、その行と、まわりの `if`、`else`、ループ、関数を調べます。候補が複数あるときに、どのファイルに書いてある include なのかを決めるのも、**読み込まれなかった**ファイルを知るのも、この情報です。

```
takumi-template-tree.php            すべてのリクエストで読み込まれる唯一のファイル。何かをするかどうかを決める
includes/
  class-tktemplatetree-tracer.php   WordPress が知らせてくること（1）と、ファイルが増えた時点（2）を記録する
  class-tktemplatetree-scanner.php  PHP のソースを、実行せずに読む（3）
  class-tktemplatetree-builder.php  3 つを合わせて 1 本の木にする
  class-tktemplatetree-cache.php    大きなテーマで、読んだ結果を覚えておく
  class-tktemplatetree-paths.php    1 つのファイルを 1 つの名前で扱う（シンボリックリンク、スラッシュ、親子のテーマ）
  class-tktemplatetree-toolbar.php  管理バーの項目と、パネルに渡すデータ
  class-tktemplatetree-settings.php 設定画面（見られる人を選ぶ）
  class-tktemplatetree-feedback.php 「Report a problem」「Send a request」のリンク
assets/
  js/panel.js                       パネル。素の JavaScript で、フレームワークもビルドも無い
  css/panel.css
```

## 必要なもの

- WordPress 6.3 以降
- PHP 7.4 以降

## インストール

### WordPress.org から（掲載後。いちばん簡単で、自動で更新されます）

まだ掲載されていません。掲載されたら、**プラグイン → 新規プラグインを追加**で「Takumi Template Tree」を検索し、**今すぐインストール** → **有効化**。以後は WordPress がプラグインを最新に保ちます。

### GitHub から（今はこちら）

1. このページの **Code → Download ZIP** で、最新のコードをダウンロードします。
2. 解凍して、フォルダー名を `takumi-template-tree-main` から `takumi-template-tree` に変えます。
3. そのフォルダーをもう一度 zip にして、WordPress の**プラグイン → 新規プラグインを追加 → プラグインのアップロード**で選び、**今すぐインストール** → **有効化**。

サーバーに SSH で入れて WP-CLI があるなら、次の方法のほうが、あとの更新が楽です。

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-template-tree.git
wp plugin activate takumi-template-tree

# あとで更新するとき
cd wp-content/plugins/takumi-template-tree && git pull
```

GitHub から入れたプラグインは、自動では更新されません。

## 使い方

1. 管理者でログインして、サイトのどれかのページを開きます。
2. 管理バーにテンプレートの名前が出ます（`single.php`、`page.php`、ブロックテーマなら `home` など）。それをクリックします。
3. ファイルをクリックすると、どう読み込まれたかが出ます。*Loaded by* の下のファイル名をクリックすると、読み込んだ側のファイルへ移ります。

最初に設定することはありません。パネルを開いていたかどうか、高さ、見方（Map / Folders）、チェックボックスの状態は、ブラウザーが覚えています。

サイトの表側に管理バーを出していないサイトでは、テンプレートの名前が入った小さなボタンが、ページの隅に出ます（見える人は同じです）。

### 見られる人を選ぶ

**設定 → Takumi Template Tree** で、木を見られる権限グループ（管理者、編集者など）に、管理者がチェックを付けます。この画面は、管理バーの項目のメニューと、プラグインの画面からも開けます。

木には、テーマのファイル名とソースの行が出ます。見せてもよい権限グループだけにチェックを付けてください。「管理者」のチェックを外すと、管理者にも木が出なくなりますが、設定画面は開けます。テンプレートを編集するリンクは、チェックに関係なく、編集する権限がある人にだけ出ます。

| キー | |
|---|---|
| 矢印キー | Map の中でファイルを移動する |
| Enter | ファイルを選ぶ |
| Esc | パネルを閉じる |

## 開発者向け

| フィルター | 決めること | 既定 |
|---|---|---|
| `tktemplatetree_capability` | 木を見るのに必要な権限。コードでこのフィルターを使うと、設定画面で選んだ権限グループは使われない | `edit_theme_options` |
| `tktemplatetree_enabled` | そのページの表示を記録するかどうか | `true` |
| `tktemplatetree_show_source` | 呼び出しや条件を、ソースのとおりに見せるかどうか | `true`。マルチサイトでは特権管理者だけ |
| `tktemplatetree_scan_budget` | 1 ページでソースを読むのに使ってよい時間（ミリ秒）。`0` で読まない | `15` |
| `tktemplatetree_cache` | 読んだ結果を、次の表示まで覚えておくかどうか | テーマから 60 個以上のファイルを読み込むページだけ |
| `tktemplatetree_loader_hooks` | プラグインが、自分で include するテンプレートの前後に実行するアクションの組 | WooCommerce のもの |

見られる人を、設定画面ではなくコードで決める例（編集者以上）:

```php
add_filter(
	'tktemplatetree_capability',
	function () {
		return 'edit_others_posts';
	}
);
```

自分のアクション 2 つのあいだでテンプレートを include するプラグインを、木に出す例:

```php
add_filter(
	'tktemplatetree_loader_hooks',
	function ( $pairs ) {
		$pairs[] = array(
			'before' => 'myplugin_before_template',
			'after'  => 'myplugin_after_template',
			'arg'    => 0,                       // Position of the file path among the action's arguments.
			'label'  => 'myplugin_template()',   // Shown as how the file was loaded.
		);
		return $pairs;
	}
);
```

## テスト

サイトは Docker のコンテナで動かします。コンテナは、スクリプトが立てて、終わったら消します。パネルのテストは、手元の headless の Chromium からそのサイトを操作します。`npm install` をしていないときは、パネルのテストだけ飛ばして、残りを実行します。

```bash
npm install && npx playwright-core install chromium   # 最初の 1 回だけ。パネルのテスト用
bin/dev-site.sh up      # MySQL と WordPress を 127.0.0.1:18086 で起動し、プラグインとテスト用のテーマを入れる
bin/dev-site.sh test    # 下の表の全部
bin/dev-site.sh check   # Plugin Check
bin/dev-site.sh down    # コンテナとボリュームを消す
```

| | 内容 | 件数 |
|---|---|---|
| **ソースの読み取り** | WordPress なしの PHP だけで動かします。include やテンプレート呼び出しのいろいろな書き方、波かっこの無い条件、`if: … endif`、`else`、ループ、クロージャ、PHP 8 の書き方。PHP 8.3 と PHP 7.4 で実行します。 | 125 |
| **通しの試験** | ファイルの読み込み方（と、読み込まれない場合）を一通り入れた、テスト用のテーマと子テーマを使います。プラグインが出した木を、テーマが実際にしていることと比べます。ほかに、誰に木が出て誰に出ないか、プラグインのテンプレート、ブロックテーマ、設定画面、時間の上限、覚えておく仕組み。 | 143 |
| **パネル** | headless の Chromium で動かします。Map、Folders、詳細、折りたたみ、絞り込み、キーボード、高さの変更、狭い画面、右から左、ダーク、管理バーの無いページ、壊れたデータ。 | 94 |

同じテストが、WordPress 7.2（PHP 8.3）と WordPress 6.3（PHP 8.2）で通ります。テスト用のテーマのほかに、Twenty Twenty-One、Twenty Twenty-Three、Twenty Twenty-Five、Storefront（WooCommerce 入り）、Astra でも動かしました。

## できないこと

- **ページを組み立てながら作ったパスは、行まで追えないことがあります。** `include $dir . $name . '.php'` のような文は、ソースを読んでも相手が決まりません。ファイルは木に出ますが、置き場所は「そのとき実行中だったテンプレートの下」で、ソースからではなく時点から決めた印が付きます。
- **ただの `include` は、回数が分かりません。** PHP の一覧には、同じファイルは 1 回しか出ません。回数を数えられるのは、WordPress を通して読み込まれたテンプレートパーツだけです。
- **プラグイン自身のコードは出しません。** ページを組み立てる途中でプラグインが読み込んだファイルのうち、出すのは、何かを出力するファイルだけです。クラスや関数のライブラリは、プラグインの動く仕組みであって、ページの組み立て方ではないからです。
- **256 KB を超えるファイルは読みません。**
- **出ない場所**: 管理画面、フィード、カスタマイザーのプレビュー、REST や AJAX のリクエスト（木を出すページがありません）。
- マルチサイトと Windows のサーバーでは、まだ試していません。

## アンインストール

プラグインの画面から削除すると、保存していたもの（選んだ権限グループと、大きなテーマのときの transient 1 つ）も消えます。テーブルは作りません。

## プライバシー

このプラグインは、どこにも何も送りません。「Report a problem」と「Send a request」は、ブラウザーで GitHub の新しい Issue の画面を開きます。あらかじめ入るのは、プラグイン・WordPress・PHP の版、テーマの種類（ブロックかクラシックか）、言語、日時だけです。サイトのアドレス、テーマの名前、ファイル名は入りません。GitHub の送信ボタンを押すまで、何も送られません。

## ライセンス

GPLv2 以降。[LICENSE](LICENSE) を見てください。
