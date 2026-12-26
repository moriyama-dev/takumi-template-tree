English | [日本語](README.ja.md)

# Takumi Template Tree

**A WordPress plugin that shows, as a tree, the files that built the page you are looking at: the template WordPress chose, every template part, every file pulled in with `include` or `require` — and the ones that were skipped this time, with the condition that kept them out.**

[Report a problem](https://github.com/moriyama-dev/takumi-template-tree/issues/new?labels=bug) · [Send a request](https://github.com/moriyama-dev/takumi-template-tree/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-template-tree/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.3%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

![The panel open under a single post: single.php on the left, the files it loads to the right, and the details of one of them](docs/map.png)

---

## Why this exists

"Which file do I have to edit to change this page?" is the first question on any WordPress site somebody else built. The name of the template answers half of it. The other half is inside that template: it calls `get_header()`, which loads a template part, which includes a file from `inc/`, but only when a sidebar is active — and none of that is visible from the outside.

A flat list of file names does not answer it either. A list says that `nav.php` was loaded. It does not say that `header.php` loaded it on line 9, that `footer.php` loaded it again, or that `sidebar.php` is missing from the page because `is_active_sidebar()` returned false.

Takumi Template Tree draws that structure. The toolbar names the template; a click opens a panel at the bottom of the page with the whole tree.

## What is in the tree

| | |
|---|---|
| **The template WordPress chose** | With the names it looked for first (`single-post-hello-world.php` › `single-post.php` › `single.php`) and the conditional tags that are true for the page. |
| **Every template part** | `get_header()`, `get_footer()`, `get_sidebar()`, `get_template_part()`, `comments_template()`, `get_search_form()`, `locate_template()`, `load_template()`. |
| **Every `include` and `require`** | However deep, placed under the file whose source includes it. |
| **Files that were not loaded this time** | A part behind `if ( is_active_sidebar( 'side' ) )`, or in the `else` branch of `have_posts()`, is drawn with a dashed outline and the condition that kept it out. |
| **Calls that find nothing** | A `get_template_part()` for a file that is not there fails silently on the page. In the tree it is drawn in red. |
| **How often** | `×3` on a part that a loop loads three times. |
| **Parent and child theme** | In different colours, so it is plain which of the two a file came from. |
| **Templates from plugins** | The ones WooCommerce loads, for example, and a main template that a plugin supplies in place of the theme's. |
| **Block themes** | The block template, its template parts and patterns, the PHP file behind each pattern, and the parts that were edited in the Site Editor and now come from the database. |
| **Theme setup** | `functions.php` and the files it brings in, in a section of their own. |

### What it says about each file

Select a file and the panel shows:

- its path, with a button to copy it;
- the theme or plugin it belongs to;
- the file that loaded it, and on which line;
- the call as it is written in the source — `get_template_part( 'template-parts/content', get_post_type() )`;
- the condition or loop around that call, and the function it sits in;
- every place it was loaded from, when there is more than one.

Many themes put a page together from functions hooked to actions: the template runs `do_action()`, and a function in another file calls `get_template_part()`. WordPress knows which template was running, but that template's source shows no such call. The panel then says where the call is written: *Call found in `inc/template-tags.php`, line 4, inside `mytheme_post_badge()`*.

### Two ways to look at it

**Map** draws who loads whom, left to right. **Folders** lists the same files by where they live on disk, the way a file manager would. Both can be filtered by file name.

![The same page in the folders view](docs/folders.png)

The panel can be resized and used from the keyboard, follows the dark colour scheme of the system, and turns around for right-to-left languages.

![A block theme, with the system set to dark](docs/block-theme-dark.png)

## Stays out of the way

A tool for looking at a site must not change how the site behaves.

- **Visitors are not affected.** The plugin's main file hooks one function. For anyone who may not see the tree it returns at once: no other file of the plugin is loaded, nothing is traced, nothing is printed.
- **Only for people you choose.** At first that is everyone who can change the theme (`edit_theme_options`): administrators, by default. An administrator can choose other roles under **Settings → Takumi Template Tree**.
- **Nothing is built until you ask.** The page carries the data as JSON; the panel is put together when it is opened. It lives in its own shadow tree, so the theme's styles do not change it and its styles do not change the theme.
- **Source is read, never run.** Line numbers, conditions and the files that were not loaded come from reading the theme's PHP files with PHP's own tokenizer.
- **Reading has a time limit.** It stops after 15 milliseconds per page. Every loaded file is still in the tree; what can be missing past the limit is line numbers and conditions, and the panel says so.
- **One setting, no tables, no requests to other servers.**

How long building the tree takes, for an administrator, on a development machine (WordPress 7.2, PHP 8.3, in Docker):

| Theme | Page | Files loaded from the theme | Time |
|---|---|---|---|
| Twenty Twenty-Five (block theme) | Blog | 8 | 1 ms |
| Twenty Twenty-One | Single post | 20 | 2 ms |
| Storefront | Blog | 13 | 2 ms |
| Astra | Blog | about 250 | 4 ms |

The panel's footer shows the figure for the page at hand.

A theme the size of Astra cannot be read in 15 ms. For a page that loads 60 or more files from the theme, what was read is kept in one transient, so each file is read once and not on every page view; an entry is used only while the file's modification time and size are unchanged. The first two views of such a theme take longer (33 to 41 ms each in the measurement above, the write included), every view after that the 4 ms in the table. Small themes are read again on every view — that is faster than fetching a stored copy — and nothing is stored for them.

## How it works

The tree is put together from three sources, none of which changes what the page does.

1. **What WordPress announces while it builds the page.** `template_include` gives the main template. The actions around `load_template()` (`wp_before_load_template`, `wp_after_load_template`) give every template part, with its nesting. The filters around block rendering give template parts and patterns in a block theme.
2. **PHP's list of included files.** It is looked at each time WordPress announces something. A file that appeared since the last look was included by whatever was running then — which is how a plain `include` gets a place in the tree, although PHP never says which file included which.
3. **The source of the files involved.** A reader built on `token_get_all()` finds every `include`, `require` and template-loading call, the line it is on, and the `if`, `else`, loop and function around it. It settles which of several possible files an include is written in, and it is the only way to know about files that were *not* loaded.

```
takumi-template-tree.php            the one file every request loads; decides whether to do anything
includes/
  class-tktemplatetree-tracer.php   records what WordPress announces (source 1) and when files appear (2)
  class-tktemplatetree-scanner.php  reads PHP source without running it (3)
  class-tktemplatetree-builder.php  puts the three together into one tree
  class-tktemplatetree-cache.php    keeps what was read from a large theme
  class-tktemplatetree-paths.php    one name per file: symlinks, slashes, child and parent folders
  class-tktemplatetree-toolbar.php  the toolbar item and the data handed to the panel
  class-tktemplatetree-settings.php the settings screen: who can see the tree
  class-tktemplatetree-feedback.php the "Report a problem" and "Send a request" links
assets/
  js/panel.js                       the panel: plain JavaScript, no framework, no build step
  css/panel.css
```

## Requirements

- WordPress 6.3 or later
- PHP 7.4 or later

## Installation

### From WordPress.org (once listed — easiest, and updates itself)

Not listed yet. Once it is: **Plugins → Add New Plugin**, search for "Takumi Template Tree", **Install Now**, **Activate**. WordPress then keeps the plugin up to date.

### From GitHub (now)

1. Download the latest code: **Code → Download ZIP** on this page.
2. Unzip it and rename the folder from `takumi-template-tree-main` to `takumi-template-tree`.
3. Zip that folder again, then in WordPress: **Plugins → Add New Plugin → Upload Plugin**, choose the zip, **Install Now**, **Activate**.

With SSH access and WP-CLI on the server, this is the easier way to stay up to date:

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-template-tree.git
wp plugin activate takumi-template-tree

# later, to update
cd wp-content/plugins/takumi-template-tree && git pull
```

A plugin installed from GitHub is not updated automatically.

## Using it

1. Log in as an administrator and visit any page of the site.
2. The toolbar shows the name of the template — `single.php`, `page.php`, `home` in a block theme. Click it.
3. Click a file to see how it was loaded. Click the name under *Loaded by* to go to the file that loaded it.

There is nothing you have to set up. The panel remembers whether it was open, its height, the view and the options, in the browser.

On a site whose front end has no toolbar, a small button with the template's name appears in a corner of the page instead, for the same people.

### Choosing who sees it

Under **Settings → Takumi Template Tree**, an administrator ticks the roles that can see the tree. The same screen is one click away in the toolbar item's menu and on the Plugins screen.

The tree shows file names and lines from the theme's source, so tick only roles you trust with that. Unticking *Administrator* hides the tree from administrators too; they can still open the settings. Links for editing a template are shown only to people who are allowed to edit it, whatever is ticked.

| Key | |
|---|---|
| Arrow keys | Move between files in the map |
| Enter | Select the file |
| Esc | Close the panel |

## For developers

| Filter | What it decides | Default |
|---|---|---|
| `tktemplatetree_capability` | The capability needed to see the tree. When code uses this filter, the roles chosen in the settings are not used. | `edit_theme_options` |
| `tktemplatetree_enabled` | Whether a page view is traced at all. | `true` |
| `tktemplatetree_show_source` | Whether calls and conditions are shown as written. | `true`; on a network, super admins only |
| `tktemplatetree_scan_budget` | Milliseconds that reading source may take for one page. `0` turns reading off. | `15` |
| `tktemplatetree_cache` | Whether what was read is kept between page views. | Only when a page loads 60 or more files from the theme |
| `tktemplatetree_loader_hooks` | The pairs of actions a plugin fires around a template it includes itself. | WooCommerce's |

Decide in code who sees the tree, instead of on the settings screen:

```php
add_filter(
	'tktemplatetree_capability',
	function () {
		return 'edit_others_posts';
	}
);
```

Teach it about a plugin that includes its templates between two actions of its own:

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

## How it is tested

The site runs in Docker containers that the scripts start and remove again. The panel's tests drive it from a headless Chromium on the host; without `npm install` they are skipped and the rest still runs.

```bash
npm install && npx playwright-core install chromium   # once, for the panel's tests
bin/dev-site.sh up      # MySQL + WordPress on 127.0.0.1:18086, plugin and test themes installed
bin/dev-site.sh test    # everything below
bin/dev-site.sh check   # Plugin Check
bin/dev-site.sh down    # remove the containers and volumes
```

| | What | Checks |
|---|---|---|
| **Source reader** | Plain PHP, no WordPress: every way of writing an include or a template call, conditions without braces, `if: … endif`, `else`, loops, closures, PHP 8 syntax. Run on PHP 8.3 and PHP 7.4. | 125 |
| **End to end** | A test theme and its child theme in which every way of loading a file — and of not loading one — happens somewhere. The tree the plugin prints is compared with what the theme is known to do. Also: who gets the tree and who does not, a plugin's templates, a block theme, the settings screen, the time limit, the cache. | 143 |
| **The panel** | In headless Chromium: the map, the folders, the details, folding, filtering, keyboard, resizing, a narrow screen, right to left, dark, a page without a toolbar, broken data. | 94 |

The same suites pass on WordPress 7.2 with PHP 8.3 and on WordPress 6.3 with PHP 8.2. Beyond the test themes, the plugin was run against Twenty Twenty-One, Twenty Twenty-Three, Twenty Twenty-Five, Storefront with WooCommerce, and Astra.

## Limits

- **A path put together while the page is built cannot always be traced to a line.** `include $dir . $name . '.php'` leaves no statement to find. The file is in the tree, placed under the template that was running, and marked as placed by timing rather than by source.
- **A plain `include` leaves no count.** PHP lists each included file once, so the tree cannot say that a file was included five times — only template parts loaded through WordPress are counted.
- **Plugins' own code is left out.** Of the files a plugin loads while the page is built, only those that print something are shown. Classes and function libraries are how the plugin works, not how the page is put together.
- **Files larger than 256 KB are not read.**
- **Not shown** in the dashboard, in feeds, in the Customizer preview, or for REST and AJAX requests: there is no page to show it on.
- Not tried on a multisite network or on a Windows server yet.

## Uninstalling

Deleting the plugin from the Plugins screen removes what it stored: the roles you chose and, for a large theme, one transient. It has no tables.

## Privacy

The plugin sends nothing anywhere. "Report a problem" and "Send a request" open a new issue on GitHub in your browser, pre-filled with the versions of the plugin, WordPress and PHP, the kind of theme (block or classic), the language and the time — no address, no theme name, no file names. Nothing is sent until you press GitHub's own submit button.

## License

GPLv2 or later. See [LICENSE](LICENSE).
