=== Takumi Template Tree ===
Contributors: yoshiromoriyama
Tags: template, theme development, template hierarchy, debug, developer
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shows, as a tree, the files that built the page you are looking at: the template, its parts, every include - and the ones skipped this time.

== Description ==

"Which file do I have to edit to change this page?" Takumi Template Tree answers that from the toolbar. It names the template WordPress chose, and a click opens a panel at the bottom of the page with everything that template loaded, drawn as a tree: `single.php` loads `header.php`, which loads `template-parts/nav.php`, which loads `nav-item.php` three times.

[Report a problem or send a request on GitHub](https://github.com/moriyama-dev/takumi-template-tree/issues)

= What is in the tree =

* **The template WordPress chose**, and the names it looked for before settling on it (`single-post-hello.php`, `single-post.php`, `single.php`), with the conditional tags that are true for the page.
* **Every template part**: `get_header()`, `get_footer()`, `get_sidebar()`, `get_template_part()`, `comments_template()`, `get_search_form()`, `locate_template()` and `load_template()`.
* **Every file pulled in with `include` or `require`**, however deep, placed under the file whose source includes it.
* **Files that were not loaded this time.** A part behind `if ( is_active_sidebar( 'side' ) )`, or in the `else` branch of `have_posts()`, is drawn with a dashed outline and the condition that kept it out.
* **Calls that find nothing.** A `get_template_part()` for a file that is not there fails silently on the page. In the tree it is drawn in red.
* **How often** a file was loaded, when a loop loads it more than once.
* **Parent and child theme** in different colours, so that it is plain which of the two a file came from.
* **Templates that plugins load**, such as WooCommerce's, and a main template that a plugin supplies in place of the theme's.
* **Block themes**: the block template, its template parts and patterns, the PHP file behind each pattern, and the parts that were edited in the Site Editor and now come from the database, with a link to open them there.
* **Theme setup**: `functions.php` and the files it brings in, in a section of their own.

= What it says about each file =

Select a file and the panel shows its path (with a button to copy it), the theme or plugin it belongs to, the file that loaded it and on which line, the call as it is written in the source, the condition or loop around it, and the function it sits in. When a template part is loaded from a function in another file - the usual way in themes built on hooks - it says which file and line that call is in.

= Two ways to look at it =

* **Map** draws who loads whom, left to right.
* **Folders** lists the same files by where they live on disk, the way a file manager would.

Both can be filtered by file name. The panel can be resized, used from the keyboard, follows the dark colour scheme of the system, and turns around for right-to-left languages.

= Stays out of the way =

* **Visitors are not affected.** For anyone who may not see the tree, the plugin runs one check and loads nothing else: no tracing, no script, no markup in the page.
* **Only for people you choose.** At first that is everyone who can change the theme (`edit_theme_options`): administrators, by default. An administrator can choose other roles under Settings > Takumi Template Tree.
* **Nothing is built until you ask.** The page carries the data; the panel itself is put together when it is opened. It lives in its own shadow tree, so the theme's styles do not change it and its styles do not change the theme.
* **Source is read, never run.** Lines, conditions and files that were not loaded come from reading the theme's PHP files with PHP's own tokenizer. Reading stops after 15 milliseconds per page.
* **One setting, no tables, no requests to other servers.** For a theme that loads many files, what was read is kept in one transient so that it is not read again on every page; it is removed when the plugin is deleted.

= For developers =

* `tktemplatetree_capability` - the capability needed to see the tree. Default `edit_theme_options`. When code uses this filter, the roles chosen in the settings are not used.
* `tktemplatetree_enabled` - return false to leave a page view alone.
* `tktemplatetree_show_source` - whether calls and conditions are shown as written. On a network, only super admins see them by default.
* `tktemplatetree_scan_budget` - how many milliseconds reading source may take for one page. Default 15; 0 turns it off.
* `tktemplatetree_cache` - whether what was read is kept between page views. By default only when a page loads 60 or more files from the theme.
* `tktemplatetree_loader_hooks` - the pairs of actions a plugin fires around a template it includes itself. WooCommerce's are there by default.

== Installation ==

1. In the dashboard, go to Plugins > Add New Plugin, search for "Takumi Template Tree", and choose Install Now, then Activate. Updates then arrive like those of any other plugin.
2. Visit any page of the site while logged in as an administrator. The toolbar shows the name of the template; click it.

There is nothing you have to set up. To let other roles see the tree, go to Settings > Takumi Template Tree.

== Frequently Asked Questions ==

= Who can see the tree? =

At first, logged-in users who can change the theme (`edit_theme_options`) - administrators, by default. An administrator can choose the roles under Settings > Takumi Template Tree. Visitors and everybody else get the page exactly as it would be without the plugin.

= Is it safe to leave active on a live site? =

Yes. Nothing is collected for visitors, and nothing about the tree is ever printed for them. For administrators, building the tree takes a few milliseconds per page; the panel shows the exact figure.

= The front end of my site has no toolbar. =

Then a small button with the template's name appears in a corner of the page, for the same people who would see the toolbar item.

= Why is a file marked "Placed here because it was included while this file was running"? =

PHP does not say which line included a file. The plugin finds the statement by reading the source, and that fails when the path is put together while the page is built - `include $dir . $name . '.php'`. The file is then placed under the template that was running at the time.

= Why does the panel say "Some details left out"? =

Reading the theme's source was stopped to keep the page fast. Every loaded file is still in the tree; some line numbers, conditions and files that were not loaded are missing. With a theme that loads many files, what was read is kept, and loading the page again reads the rest.

= Does it show the files of plugins? =

It shows the templates plugins load while the page is being built - files that print part of the page. The classes and function libraries a plugin loads along the way are left out: they are how the plugin works, not how the page is put together.

= Does it work with block themes? =

Yes. The tree shows the block template, its template parts and patterns, and which of them were edited in the Site Editor.

== Screenshots ==

1. The map: `single.php` on the left, the files it loads to the right. Green is the child theme, blue its parent; the file selected here is loaded three times, by a loop.
2. A file that was not loaded, and the condition that kept it out. The part in red is asked for, but the file does not exist.
3. The same page in the Folders view: the files by where they live on disk.
4. A block theme, with the system set to dark. The footer was edited in the Site Editor, so it comes from the database.
5. Settings: which roles can see the tree.

== Changelog ==

= 0.1.0 =
* First version.
