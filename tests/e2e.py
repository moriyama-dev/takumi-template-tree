#!/usr/bin/env python3
"""End-to-end tests for Takumi Template Tree.

Run through bin/dev-site.sh test, which starts nothing itself: it expects the
development site to be up, copies the plugin and the fixture themes into it,
and passes the site's address and passwords in the environment.

Each test asks the site for a page as a logged-in user, takes the JSON the
plugin printed at the end of that page, and compares the tree in it with
what the fixture theme is known to do.

    tests/e2e.py                 run everything
    tests/e2e.py classic block   run only these groups
    tests/e2e.py --dump /path/   print the tree for one page and stop
"""

import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

URL = os.environ.get('TTT_URL', 'http://127.0.0.1:18086')
WP = os.environ.get('TTT_WP', os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'bin', 'dev-site.sh'))

PASSED = 0
FAILED = 0


def check(description, condition, detail=''):
    """Record one expectation."""
    global PASSED, FAILED
    if condition:
        PASSED += 1
        print('  ok    ' + description)
    else:
        FAILED += 1
        print('  FAIL  ' + description + (' (' + str(detail)[:400] + ')' if detail != '' else ''))


def equal(description, actual, wanted):
    check(description, actual == wanted, 'got %r, wanted %r' % (actual, wanted))


def wp(*args):
    """Run WP-CLI against the site and return what it printed."""
    result = subprocess.run([WP, 'wp'] + list(args), capture_output=True, text=True)
    if result.returncode != 0:
        raise RuntimeError('wp %s failed: %s' % (' '.join(args), result.stderr.strip()[:400]))
    return result.stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Stops at a redirect instead of following it."""

    def redirect_request(self, *args, **kwargs):
        return None


class Visitor:
    """A browser, as far as cookies go."""

    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def login(self, user, password):
        data = urllib.parse.urlencode({
            'log': user,
            'pwd': password,
            'wp-submit': 'Log In',
            'redirect_to': URL + '/wp-admin/',
            'testcookie': '1',
        }).encode()
        request = urllib.request.Request(URL + '/wp-login.php', data=data, headers={'Cookie': 'wordpress_test_cookie=WP%20Cookie%20check'})
        # The answer is a redirect that sets the cookies. It is not followed:
        # the request after it would still carry the header above instead of
        # the new cookies, and WordPress would log the visitor out again.
        once = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)
        try:
            once.open(request).read()
        except urllib.error.HTTPError as error:
            if error.code not in (301, 302, 303):
                raise
        if not any(cookie.name.startswith('wordpress_logged_in') for cookie in self.jar):
            raise RuntimeError('could not log in as ' + user)
        return self

    def get(self, path):
        """Return (status, body) for a path on the site."""
        try:
            with self.opener.open(URL + path) as response:
                return response.status, response.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode('utf-8', 'replace')

    def post(self, path, fields):
        """Send a form, follow the redirect, and return (status, body)."""
        try:
            with self.opener.open(URL + path, data=urllib.parse.urlencode(fields).encode()) as response:
                return response.status, response.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode('utf-8', 'replace')

    def tree(self, path):
        """The data the plugin printed on a page, or None."""
        return data_in(self.get(path)[1])


def data_in(html):
    found = re.search(r'<script[^>]*\bid="tktemplatetree-data"[^>]*>(.*?)</script>', html, re.S)
    return json.loads(found.group(1)) if found else None


def walk(node, parent=None):
    """Every node below and including this one, with its parent."""
    yield node, parent
    for child in node.get('ch', []):
        yield from walk(child, node)


def name_of(node):
    return node.get('p') or node.get('l') or ''


def find(tree, name, **fields):
    """Nodes whose path or label is `name` and whose other fields match."""
    out = []
    for node, parent in walk(tree):
        if name_of(node) != name:
            continue
        if all(node.get(key) == value for key, value in fields.items()):
            out.append((node, parent))
    return out


def one(tree, name, **fields):
    """The single node with that name; (None, None) when there is not exactly one."""
    found = find(tree, name, **fields)
    return found[0] if len(found) == 1 else (None, None)


def children(node):
    return [name_of(child) for child in node.get('ch', [])]


def dump(node, depth=0):
    bits = [node.get('k', '?'), node.get('b', '')]
    for key in ('s', 'n', 'ln', 'inf', 'x', 'el', 'lp', 'db'):
        if key in node:
            bits.append('%s=%s' % (key, node[key]))
    line = '%s%s  [%s]' % ('    ' * depth, name_of(node), ' '.join(str(bit) for bit in bits if bit != ''))
    for key in ('v', 'c', 'sc'):
        if key in node:
            line += '\n%s    %s: %s' % ('    ' * depth, key, node[key])
    print(line)
    for child in node.get('ch', []):
        dump(child, depth + 1)


def dump_page(visitor, path):
    data = visitor.tree(path)
    if data is None:
        print('no data on ' + path)
        return
    print('label:', data.get('label'), '| theme:', data.get('themeTag'))
    print('is:', ' '.join(data.get('is', [])))
    for entry in data.get('hierarchy', []):
        print('hierarchy %s: %s' % (entry['type'], ', '.join(('[%s]' if name['hit'] else '%s') % name['n'] for name in entry['names'])))
    print('stats:', data.get('stats'))
    print('--- tree')
    if data.get('tree'):
        dump(data['tree'])
    print('--- setup')
    for node in data.get('setup', []):
        dump(node)


# ------------------------------------------------------------------ the tests


def test_access(admin):
    print('Who sees it')
    wp('theme', 'activate', 'ttt-classic-child')

    status, html = Visitor().get('/')
    equal('a visitor gets the page', status, 200)
    check('  with no tree data in it', data_in(html) is None)
    check('  and none of the plugin\'s files', 'takumi-template-tree' not in html and 'tktemplatetree' not in html, 'the plugin left a trace in the page')

    subscriber = Visitor().login('ttt-subscriber', os.environ['TTT_SUBSCRIBER_PASSWORD'])
    html = subscriber.get('/')[1]
    check('a subscriber gets no tree data', data_in(html) is None)
    check('  and none of the plugin\'s files', 'tktemplatetree' not in html)

    editor = Visitor().login('ttt-editor', os.environ['TTT_EDITOR_PASSWORD'])
    check('an editor gets no tree data', data_in(editor.get('/')[1]) is None)

    html = admin.get('/')[1]
    data = data_in(html)
    check('an administrator gets the tree data', data is not None and data.get('tree') is not None)
    check('  the toolbar item names the template', re.search(r'''id=["']wp-admin-bar-tktemplatetree["'].*?<span class="ab-label tktemplatetree-file">index\.php</span>''', html, re.S) is not None)
    check('  with its path in the menu', 'themes/ttt-classic/index.php' in html)
    check('  and the theme and its parent', 'TTT Classic Child (child of TTT Classic)' in html)
    tag = re.search(r'<script[^>]+assets/js/panel\.js[^>]*>', html)
    check('  the panel script is loaded with defer', tag is not None and re.search(r'\sdefer[\s=>]', tag.group(0)) is not None)
    check('  no absolute server path is in the data', '/var/www/html' not in json.dumps(data))

    check('a feed carries no tree data', data_in(admin.get('/feed/')[1]) is None)


def block_theme():
    """A block theme that came with this WordPress, or None."""
    themes = wp('theme', 'list', '--field=name').split()
    return next((name for name in ('twentytwentyfive', 'twentytwentyfour', 'twentytwentythree') if name in themes), None)


SETTINGS = '/wp-admin/options-general.php?page=takumi-template-tree'


def ticked(html):
    """The roles whose box is ticked on the settings screen."""
    boxes = re.findall(r'<input type="checkbox" name="tktemplatetree_roles\[\]"[^>]*>', html)
    return [re.search(r'value="([^"]*)"', box).group(1) for box in boxes if 'checked' in box]


def form_fields(html):
    """The hidden fields of the settings form."""
    form = re.search(r'<form action="options\.php".*?</form>', html, re.S).group(0)
    fields = []
    for tag in re.findall(r'<input type=["\']hidden["\'][^>]*>', form):
        name = re.search(r'\bname=["\']([^"\']*)', tag).group(1)
        fields.append((name, re.search(r'\bvalue=["\']([^"\']*)', tag).group(1).replace('&amp;', '&')))
    return fields


def save(admin, roles):
    fields = form_fields(admin.get(SETTINGS)[1])
    return admin.post('/wp-admin/options.php', fields + [('tktemplatetree_roles[]', role) for role in roles])[1]


def test_settings(admin):
    print('Choosing who sees it')
    wp('theme', 'activate', 'ttt-classic-child')
    wp('eval', 'delete_option( "tktemplatetree_roles" );')
    editor = Visitor().login('ttt-editor', os.environ['TTT_EDITOR_PASSWORD'])
    subscriber = Visitor().login('ttt-subscriber', os.environ['TTT_SUBSCRIBER_PASSWORD'])

    try:
        status, html = admin.get(SETTINGS)
        equal('an administrator can open the settings screen', status, 200)
        equal('  at first the roles that can change the theme are ticked', ticked(html), ['administrator'])
        check('  with the ways to report a problem and send a request', 'issues/new?labels=bug' in html and 'issues/new?labels=enhancement' in html)
        equal('an editor cannot open it', editor.get(SETTINGS)[0], 403)
        check('the plugin\'s row links to it', 'options-general.php?page=takumi-template-tree' in admin.get('/wp-admin/plugins.php')[1].split('id="deactivate-takumi-template-tree"')[0].rsplit('<tr', 1)[-1])
        check('the toolbar menu links to it', 'wp-admin-bar-tktemplatetree-settings' in admin.get('/')[1])

        html = save(admin, ['administrator', 'editor'])
        check('saving says so', 'Settings saved.' in html)
        equal('  and the boxes stay as they were left', sorted(ticked(html)), ['administrator', 'editor'])
        html = editor.get('/')[1]
        data = data_in(html)
        check('an editor now gets the tree', data is not None and data.get('tree') is not None)
        check('  without a link to the settings', 'wp-admin-bar-tktemplatetree-settings' not in html)
        check('  an administrator still does', data_in(admin.get('/')[1]) is not None)
        check('  a subscriber still does not', data_in(subscriber.get('/')[1]) is None)
        check('  a visitor still does not', 'tktemplatetree' not in Visitor().get('/')[1])

        wp('theme', 'activate', block_theme())
        check('  an editor gets no links to the Site Editor', 'site-editor.php' not in json.dumps(editor.tree('/')))
        wp('theme', 'activate', 'ttt-classic-child')

        fields = form_fields(admin.get(SETTINGS)[1])
        status = editor.post('/wp-admin/options.php', fields + [('tktemplatetree_roles[]', 'subscriber')])[0]
        equal('an editor cannot change the setting', status, 403)
        forged = [(name, 'forged' if '_wpnonce' == name else value) for name, value in fields]
        status = admin.post('/wp-admin/options.php', forged + [('tktemplatetree_roles[]', 'subscriber')])[0]
        equal('nor can a form without a valid nonce', status, 403)
        equal('  it is as it was', sorted(ticked(admin.get(SETTINGS)[1])), ['administrator', 'editor'])

        save(admin, ['editor', 'no-such-role', '<script>'])
        equal('names that are not roles are dropped', json.loads(wp('option', 'get', 'tktemplatetree_roles', '--format=json')), ['editor'])
        check('an administrator whose role is not ticked gets no tree', data_in(admin.get('/')[1]) is None)
        equal('  but can still open the settings', admin.get(SETTINGS)[0], 200)

        html = save(admin, [])
        equal('no box ticked means nobody', ticked(html), [])
        check('  not even an administrator', data_in(admin.get('/')[1]) is None)

        check('code that uses the filter has the last word', data_in(admin.get('/?ttt_capability=edit_theme_options')[1]) is not None)
        html = admin.get(SETTINGS + '&ttt_capability=edit_others_posts')[1]
        check('  the screen says so and offers nothing to save', 'Code on this site decides' in html and 'id="submit"' not in html)
        equal('  and shows who that is', sorted(ticked(html)), ['administrator', 'editor'])
    finally:
        wp('eval', 'delete_option( "tktemplatetree_roles" );')

    check('without a choice, administrators see it and editors do not', data_in(admin.get('/')[1]) is not None and data_in(editor.get('/')[1]) is None)


def test_classic(admin):
    print('Classic theme with a child theme: blog index')
    wp('theme', 'activate', 'ttt-classic-child')
    data = admin.tree('/')
    tree = data['tree']

    equal('the main template is the parent theme\'s index.php', (tree.get('p'), tree.get('b'), tree.get('k')), ('index.php', 'parent', 'template'))
    equal('  the toolbar label matches', data['label'], 'index.php')
    hits = [name['n'] for entry in data['hierarchy'] for name in entry['names'] if name['hit']]
    equal('  the hierarchy marks index.php as chosen', hits, ['index.php'])
    equal('  after looking for front-page.php and home.php', [name['n'] for entry in data['hierarchy'] for name in entry['names']], ['front-page.php', 'home.php', 'index.php'])
    equal('  each under the kind of page it belongs to', [entry['type'] for entry in data['hierarchy']], ['frontpage', 'home'])
    check('  is_home is among the true conditional tags', 'is_home' in data['is'], data['is'])

    equal('index.php loads, in order', children(tree), ['header.php', 'template-parts/content.php', 'template-parts/content-none.php', 'sidebar.php', 'footer.php'])

    header, _ = one(tree, 'header.php')
    equal('header.php is a header loaded by get_header()', (header.get('k'), header.get('v'), header.get('ln')), ('header', 'get_header()', 1))
    equal('  and loads the navigation part', children(header), ['template-parts/nav.php'])

    navs = find(tree, 'template-parts/nav.php')
    equal('nav.php appears under the header and under the footer', sorted(name_of(parent) for _, parent in navs), ['footer.php', 'header.php'])
    item, parent = find(tree, 'template-parts/nav-item.php')[0]
    equal('nav-item.php is loaded three times by nav.php', (item.get('n'), name_of(parent)), (3, 'template-parts/nav.php'))
    check('  from inside a loop', item.get('lp') == 1 and 'foreach' in item.get('c', ''), item)
    equal('  with the call as written', item.get('v'), "get_template_part( 'template-parts/nav', 'item', array( 'item' => $ttt_item ) )")

    content, _ = one(tree, 'template-parts/content.php')
    equal('content.php is loaded once per post', content.get('n'), 3)
    equal('  by the call with a name decided at run time', content.get('v'), "get_template_part( 'template-parts/content', get_post_type() )")
    check('  inside the loop', content.get('lp') == 1 and content.get('c', '').startswith('while ( have_posts() )'), content)
    badge, parent = one(tree, 'template-parts/badge.php')
    check('badge.php, loaded from a function, sits under the template that called it', badge is not None and name_of(parent) == 'template-parts/content.php' and badge.get('n') == 3, badge)
    equal('  and says where that function\'s call is written', (badge.get('in'), badge.get('ln'), badge.get('sc')), ({'b': 'parent', 'p': 'inc/template-tags.php'}, 4, 'ttt_classic_badge()'))
    equal('  with the call itself', badge.get('v'), "get_template_part( 'template-parts/badge' )")

    none, _ = one(tree, 'template-parts/content-none.php')
    equal('content-none.php is shown as not loaded', none.get('s'), 'unloaded')
    check('  in the else branch of the have_posts() check', none.get('el') == 1 and none.get('c') == 'if ( have_posts() )', none)
    equal('  with its line', none.get('ln'), 8)

    sidebar, _ = one(tree, 'sidebar.php')
    equal('sidebar.php is shown as not loaded', (sidebar.get('s'), sidebar.get('k')), ('unloaded', 'sidebar'))
    equal('  with the condition that was false', sidebar.get('c'), "if ( is_active_sidebar( 'ttt-side' ) )")

    footer, _ = one(tree, 'footer.php')
    equal('footer.php is a footer', footer.get('k'), 'footer')

    print('Classic theme: what functions.php brings in')
    setup = {name_of(node): node for node in data['setup']}
    equal('both functions.php files are there, the child theme\'s first', [(name_of(node), node.get('b')) for node in data['setup']], [('functions.php', 'child'), ('functions.php', 'parent')])
    child_fn = data['setup'][0]
    parent_fn = data['setup'][1]
    equal('the child theme\'s functions.php includes its own file', [(name_of(node), node.get('b')) for node in child_fn.get('ch', [])], [('inc/child-extras.php', 'child')])
    equal('the parent theme\'s functions.php includes, in order', children(parent_fn), ['inc/setup.php', 'inc/template-tags.php', 'inc/admin-only.php', 'inc/late.php'])

    deep, parent = one(parent_fn, 'inc/sub/deep.php')
    check('a file included with a relative path sits under the file that included it', deep is not None and name_of(parent) == 'inc/setup.php' and deep.get('ln') == 6, deep)
    admin_only, _ = one(parent_fn, 'inc/admin-only.php')
    equal('a file that only loads in the dashboard is shown as not loaded', (admin_only.get('s'), admin_only.get('c')), ('unloaded', 'if ( is_admin() )'))
    late, _ = one(parent_fn, 'inc/late.php')
    equal('a file required inside a function is loaded, and says where', (late.get('s'), late.get('sc')), (None, 'ttt_classic_late()'))
    tags, _ = one(parent_fn, 'inc/template-tags.php')
    check('a call inside a function is not reported as a skipped file', 'ch' not in tags, tags)
    check('nothing in the tree is marked as a guess', not any(node.get('inf') for root in [tree] + data['setup'] for node, _ in walk(root)), 'a node is marked as inferred')

    equal('counts: loaded', data['stats']['loaded'], sum(1 for root in [tree] + data['setup'] for node, _ in walk(root) if 's' not in node))
    equal('counts: not loaded', data['stats']['unloaded'], 3)
    check('built in well under 50 ms', data['stats']['ms'] < 50, data['stats'])

    print('Classic theme: a single post')
    post = wp('post', 'list', '--post_type=post', '--name=ttt-second', '--field=ID')
    wp('post', 'update', post, '--comment_status=open')
    data = admin.tree('/ttt-second/')
    tree = data['tree']

    equal('the main template is single.php', (tree.get('p'), tree.get('b')), ('single.php', 'parent'))
    names = [name['n'] for name in data['hierarchy'][0]['names']]
    check('WordPress looked for the more specific names first', names[-1] == 'single.php' and 'single-post-ttt-second.php' in names and 'single-post.php' in names, names)
    equal('single.php loads, in order', children(tree), ['header.php', 'template-parts/content-single.php', 'partials/share.php', 'comments.php', 'searchform.php', 'template-parts/does-not-exist.php', 'partials/debug.php', 'footer.php'])

    single, _ = one(tree, 'template-parts/content-single.php')
    equal('the child theme\'s copy of content-single.php is the one loaded', single.get('b'), 'child')

    share, _ = one(tree, 'partials/share.php')
    equal('share.php, loaded with a plain include, is under single.php', (share.get('k'), share.get('ln'), share.get('v')), ('include', 7, "include __DIR__ . '/partials/share.php'"))
    equal('  it brings in icons.php and related.php', children(share), ['partials/icons.php', 'template-parts/related.php'])
    icons, _ = one(tree, 'partials/icons.php')
    equal('  icons.php with require_once', (icons.get('k'), icons.get('v')), ('include', "require_once dirname( __FILE__ ) . '/icons.php'"))
    related, _ = one(tree, 'template-parts/related.php')
    equal('  related.php with get_template_part(), called from the included file', (related.get('k'), related.get('ln')), ('part', 4))

    comments, _ = one(tree, 'comments.php')
    equal('comments.php is the comments template', (comments.get('k'), comments.get('v')), ('comments', 'comments_template()'))
    equal('  with the condition around it', comments.get('c'), 'if ( comments_open() || get_comments_number() )')
    search, _ = one(tree, 'searchform.php')
    equal('searchform.php is the search form', (search.get('k'), search.get('v')), ('searchform', 'get_search_form()'))

    missing, _ = one(tree, 'template-parts/does-not-exist.php')
    equal('a part that does not exist is shown as missing', (missing.get('s'), missing.get('x')), ('missing', 1))
    debug, _ = one(tree, 'partials/debug.php')
    equal('a file behind a false condition is shown as not loaded', (debug.get('s'), debug.get('c')), ('unloaded', "if ( is_user_logged_in() && isset( $_GET['ttt'] ) )"))
    footer, _ = one(tree, 'footer.php')
    equal('get_footer( \'wide\' ) falls back to footer.php', (footer.get('k'), footer.get('v')), ('footer', "get_footer( 'wide' )"))

    data = admin.tree('/ttt-second/?ttt=1')
    debug, _ = one(data['tree'], 'partials/debug.php')
    check('once the condition is true the file is loaded', debug is not None and 's' not in debug and debug.get('ln') == 18, debug)

    print('Classic theme: pages')
    data = admin.tree('/ttt-page/')
    tree = data['tree']
    equal('the main template is page.php', tree.get('p'), 'page.php')
    equal('page.php loads, in order', children(tree), ['header-slim.php', 'template-parts/content-page.php', 'partials/cta.php', 'partials/extra.php', 'footer.php'])
    slim, _ = one(tree, 'header-slim.php')
    equal('the named header comes from the child theme', (slim.get('b'), slim.get('k'), slim.get('v')), ('child', 'header', "get_header( 'slim' )"))
    banner, parent = one(tree, 'partials/child-banner.php')
    check('  and includes a file of the child theme', banner is not None and name_of(parent) == 'header-slim.php' and banner.get('b') == 'child', banner)
    cta, _ = one(tree, 'partials/cta.php')
    equal('locate_template() with load: the first file that exists', (cta.get('k'), cta.get('ln')), ('part', 9))
    extra, _ = one(tree, 'partials/extra.php')
    check('load_template() on a path found earlier', extra is not None and 's' not in extra, extra)

    data = admin.tree('/ttt-wide/')
    equal('a page template in a subfolder is the main template', data['tree'].get('p'), 'templates/wide.php')
    check('  and the hierarchy shows it was asked for by name', data['hierarchy'][0]['names'][0] == {'n': 'templates/wide.php', 'hit': True}, data['hierarchy'])

    print('Classic theme: not found, and a template from a plugin')
    status, html = admin.get('/ttt-no-such-page/')
    data = data_in(html)
    equal('a missing page answers 404', status, 404)
    equal('  with 404.php as the main template', data['tree'].get('p'), '404.php')
    notice, parent = one(data['tree'], 'ttt-test-templates/notice.php')
    check('a file a plugin includes between two actions is placed under the template', notice is not None and name_of(parent) == '404.php' and notice.get('b') == 'mu' and notice.get('v') == 'wc_get_template()', notice)
    inner, parent = one(data['tree'], 'ttt-test-templates/notice-inner.php')
    check('  and what that file includes is placed under it', inner is not None and name_of(parent) == 'ttt-test-templates/notice.php', inner)
    code = [name_of(node) for node, _ in walk(data['tree']) if 'fixture-' in name_of(node)]
    equal('  the classes, functions and data the plugin loads along the way are left out', code, [])

    data = admin.tree('/?ttt_plugin_template=1')
    equal('a template supplied by a plugin is the main template', (data['tree'].get('p'), data['tree'].get('b')), ('ttt-test-templates/full-page.php', 'mu'))
    equal('  and still loads the theme\'s header and footer', children(data['tree']), ['header.php', 'footer.php'])
    header, _ = one(data['tree'], 'header.php')
    check('  its source is read too, for the line of each call', header.get('ln', 0) > 0 and header.get('v') == 'get_header()', header)
    check('  no file name in the hierarchy is marked as chosen', not any(name['hit'] for entry in data['hierarchy'] for name in entry['names']), data['hierarchy'])

    print('Classic theme without a child theme')
    wp('theme', 'activate', 'ttt-classic')
    data = admin.tree('/ttt-page/')
    tree = data['tree']
    equal('files belong to "theme", not "parent"', (tree.get('p'), tree.get('b')), ('page.php', 'theme'))
    header = tree['ch'][0]
    equal('get_header( \'slim\' ) falls back to header.php', (name_of(header), header.get('v')), ('header.php', "get_header( 'slim' )"))
    equal('only one functions.php is listed', [(name_of(node), node.get('b')) for node in data['setup']], [('functions.php', 'theme')])
    wp('theme', 'activate', 'ttt-classic-child')


def test_block(admin):
    print('Block theme')
    theme = block_theme()
    if theme is None:
        check('a bundled block theme is installed', False)
        return
    wp('theme', 'activate', theme)
    try:
        html = admin.get('/')[1]
        data = data_in(html)
        tree = data['tree']
        equal('the main template is a block template', tree.get('k'), 'block-template')
        check('  from the theme\'s templates folder', tree.get('p', '').startswith('templates/') and tree.get('p', '').endswith('.html') and tree.get('b') == 'theme', tree)
        check('  the frame, template-canvas.php, is not shown as a file', not find(tree, 'wp-includes/template-canvas.php'))
        check('  it can be opened in the Site Editor', 'site-editor.php' in tree.get('edit', ''), tree.get('edit'))
        hits = [name['n'] for entry in data['hierarchy'] for name in entry['names'] if name['hit']]
        check('  the hierarchy marks one .html name as chosen', len(hits) == 1 and hits[0].endswith('.html') and hits[0] == tree['p'].split('/')[-1], (hits, tree.get('p')))
        check('  the toolbar label is the template\'s slug', re.search(r'<span class="ab-label tktemplatetree-file">' + re.escape(tree['slug']) + '</span>', html) is not None, tree.get('slug'))

        parts = [node for node, _ in walk(tree) if node.get('k') == 'block-part']
        check('it brings in template parts', len(parts) >= 2, [name_of(node) for node in parts])
        check('  each from the theme\'s parts folder', all(node.get('p', '').startswith('parts/') and node.get('p', '').endswith('.html') for node in parts), [node.get('p') for node in parts])
        check('  a header and a footer among them', {'parts/header.html', 'parts/footer.html'} <= {node.get('p') for node in parts}, [node.get('p') for node in parts])
        patterns = [(node, parent) for node, parent in walk(tree) if node.get('k') == 'pattern']
        check('patterns used by the template are in the tree', len(patterns) >= 1, [name_of(node) for node, _ in patterns])
        check('  with the PHP file that defines each', all(node.get('p', '').startswith('patterns/') and node.get('p', '').endswith('.php') for node, _ in patterns), [(node.get('l'), node.get('p')) for node, _ in patterns])
        check('  nested where they are used', any(parent is not None and parent.get('k') == 'block-part' for _, parent in patterns), [(name_of(node), name_of(parent)) for node, parent in patterns])
        check('  and a pattern\'s own file is not also listed as included by it', not any(name_of(child) == name_of(node) for node, _ in patterns for child in node.get('ch', [])))
        check('no absolute server path is in the data', '/var/www/html' not in json.dumps(data))

        # Edit the header in the "Site Editor": a wp_template_part post takes over from the file.
        post = wp('eval', '''
            $id = wp_insert_post( array( "post_type" => "wp_template_part", "post_status" => "publish", "post_name" => "header", "post_title" => "Header", "post_content" => "<!-- wp:paragraph --><p>Edited header</p><!-- /wp:paragraph -->" ) );
            wp_set_object_terms( $id, get_stylesheet(), "wp_theme" );
            wp_set_object_terms( $id, "header", "wp_template_part_area" );
            echo $id;
        ''')
        try:
            tree = admin.tree('/')['tree']
            edited = [node for node, _ in walk(tree) if node.get('k') == 'block-part' and node.get('slug') == 'header']
            check('a template part edited in the Site Editor is marked as coming from the database', len(edited) == 1 and edited[0].get('db') == 1 and edited[0].get('b') == 'db', edited)
            check('  and says which theme file it replaces', edited and edited[0].get('over', {}).get('p') == 'parts/header.html', edited)
        finally:
            wp('post', 'delete', post, '--force')

        data = admin.tree('/ttt-second/')
        check('a single post uses another block template', data['tree'].get('k') == 'block-template' and data['tree'].get('slug') != tree.get('slug'), data['tree'].get('slug'))
    finally:
        wp('theme', 'activate', 'ttt-classic-child')


def loaded(data):
    """The names of every file a page loaded, in the order of the tree."""
    return [name_of(node) for root in [data['tree']] + data['setup'] for node, _ in walk(root) if 's' not in node]


def test_reading(admin):
    print('Reading the theme\'s source: the time limit')
    wp('theme', 'activate', 'ttt-classic-child')
    wp('eval', 'delete_transient( "tktemplatetree_scans" );')
    stored = 'var_export( get_transient( "tktemplatetree_scans" ) );'
    try:
        plain = admin.tree('/ttt-second/')
        check('a small theme is read on every page view', plain['stats']['scans'] > 0 and plain['stats']['recalled'] == 0, plain['stats'])
        equal('  all of it', plain['stats']['partial'], False)
        equal('  and nothing is stored', wp('eval', stored), 'false')

        none = admin.tree('/ttt-second/?ttt_budget=0')
        equal('with no time allowed for reading, no file is read', none['stats']['scans'], 0)
        equal('  the page says that details are left out', none['stats']['partial'], True)
        equal('  every loaded file is still in the tree', sorted(loaded(none)), sorted(loaded(plain)))
        check('  what only the source can tell is missing: lines, conditions, files not loaded', not any('ln' in node or 'c' in node or node.get('s') == 'unloaded' for root in [none['tree']] + none['setup'] for node, _ in walk(root)))
        equal('  nothing is stored', wp('eval', stored), 'false')

        print('Reading the theme\'s source: what is kept between page views')
        first = admin.tree('/ttt-second/?ttt_cache=1')
        check('a theme whose reading is kept is read on the first view', first['stats']['scans'] > 0 and first['stats']['recalled'] == 0, first['stats'])
        second = admin.tree('/ttt-second/?ttt_cache=1')
        equal('  and not on the second', (second['stats']['scans'], second['stats']['recalled']), (0, first['stats']['scans']))
        equal('  the tree is the same as when everything is read', second['tree'], plain['tree'])
        equal('  and so is what was loaded before the template', second['setup'], plain['setup'])

        other = admin.tree('/ttt-page/?ttt_cache=1')
        check('another page reads only the files not seen before', 0 < other['stats']['scans'] < first['stats']['scans'] and other['stats']['recalled'] > 0, other['stats'])

        wp('eval', 'touch( get_template_directory() . "/single.php", time() + 60 );')
        third = admin.tree('/ttt-second/?ttt_cache=1')
        equal('a file that changed is read again, and only that one', (third['stats']['scans'], third['stats']['recalled']), (1, first['stats']['scans'] - 1))
        equal('  with the same tree', third['tree'], plain['tree'])

        wp('theme', 'activate', 'ttt-classic')
        alone = admin.tree('/ttt-second/?ttt_cache=1')
        check('what was kept for one theme is not used for another', alone['stats']['recalled'] == 0 and alone['stats']['scans'] > 0, alone['stats'])
    finally:
        wp('eval', 'delete_transient( "tktemplatetree_scans" );')
        wp('theme', 'activate', 'ttt-classic-child')


GROUPS = {
    'access': test_access,
    'settings': test_settings,
    'classic': test_classic,
    'reading': test_reading,
    'block': test_block,
}


def main():
    args = sys.argv[1:]
    admin = Visitor().login('admin', os.environ['TTT_ADMIN_PASSWORD'])

    if args and args[0] == '--dump':
        dump_page(admin, args[1] if len(args) > 1 else '/')
        return 0

    for name in args:
        if name not in GROUPS:
            print('no such test group: %s (there are: %s)' % (name, ' '.join(GROUPS)))
            return 2

    for name in args or list(GROUPS):
        GROUPS[name](admin)

    print()
    print('passed %d, failed %d' % (PASSED, FAILED))
    return 0 if FAILED == 0 else 1


if __name__ == '__main__':
    sys.exit(main())
