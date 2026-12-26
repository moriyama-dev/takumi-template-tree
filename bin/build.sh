#!/usr/bin/env bash
#
# Build the distribution zip for WordPress.org.
#
#   bin/build.sh
#
# writes ../takumi-template-tree-dist/takumi-template-tree-<version>.zip and
# lists what is in it.
#
# The zip is written straight from the working tree. What must not ship is
# left out here rather than removed from the repository: dotfiles (Plugin
# Check rejects them), development tooling, tests, the Markdown files and the
# pictures they show, and compiled translations. Only languages/*.pot is
# shipped - bundling .po/.mo breaks the guidelines, because translation is
# handled by translate.wordpress.org.
#
set -euo pipefail

SLUG="takumi-template-tree"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$(cd "${ROOT}/.." && pwd)/${SLUG}-dist"

VERSION="$(grep -m1 '^ \* Version:' "${ROOT}/${SLUG}.php" | awk '{print $3}')"
STABLE="$(grep -m1 '^Stable tag:' "${ROOT}/readme.txt" | awk '{print $3}')"
CONSTANT="$(grep -m1 "define( 'TKTEMPLATETREE_VERSION'" "${ROOT}/${SLUG}.php" | sed -E "s/.*'([^']+)' \);.*/\1/")"

if [ "${VERSION}" != "${STABLE}" ]; then
	echo "ERROR: plugin header Version (${VERSION}) != readme.txt Stable tag (${STABLE})" >&2
	exit 1
fi
if [ "${VERSION}" != "${CONSTANT}" ]; then
	echo "ERROR: plugin header Version (${VERSION}) != TKTEMPLATETREE_VERSION (${CONSTANT})" >&2
	exit 1
fi

mkdir -p "${DIST}"

# Built with Python's zipfile rather than the zip binary, which is not present
# on every machine. Nothing here needs a system package.
python3 - "${ROOT}" "${DIST}" "${SLUG}" "${VERSION}" <<'PY'
import fnmatch, os, sys, zipfile

root, dist, slug, version = sys.argv[1:5]
archive = os.path.join(dist, '{}-{}.zip'.format(slug, version))

SKIP_DIRS = {'bin', 'tests', 'docs', 'dist', 'node_modules'}
SKIP_FILES = ['*.md', '*.zip', 'package.json', 'package-lock.json', '*.po', '*.mo']


def wanted(name):
    return not name.startswith('.') and not any(fnmatch.fnmatch(name, pattern) for pattern in SKIP_FILES)


with zipfile.ZipFile(archive, 'w', zipfile.ZIP_DEFLATED) as z:
    for folder, dirs, files in os.walk(root):
        dirs[:] = sorted(d for d in dirs if not d.startswith('.') and not (folder == root and d in SKIP_DIRS))
        for name in sorted(files):
            if wanted(name):
                path = os.path.join(folder, name)
                z.write(path, os.path.join(slug, os.path.relpath(path, root)))

print('Built {} (version {})'.format(archive, version))
print()
print('Contents:')
with zipfile.ZipFile(archive) as z:
    for info in z.infolist():
        print('  {:>8}  {}'.format(info.file_size, info.filename))
PY
