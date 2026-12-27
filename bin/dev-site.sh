#!/usr/bin/env bash
#
# Throwaway WordPress site in Docker for developing and testing this plugin.
#
#   bin/dev-site.sh up       start MySQL + WordPress, install WordPress, deploy and activate the plugin
#   bin/dev-site.sh deploy   copy the working tree and the test themes into the site again
#   bin/dev-site.sh test     run the source-reader tests, the end-to-end tests and the panel's tests
#   bin/dev-site.sh unit     run only the source-reader tests (needs no site)
#   bin/dev-site.sh ui       run only the panel's tests, in headless Chromium (needs "npm install")
#   bin/dev-site.sh check    Plugin Check and debug.log
#   bin/dev-site.sh pot      regenerate languages/takumi-template-tree.pot
#   bin/dev-site.sh shots    take the WordPress.org screenshots; changes the site's content, so "down" afterwards
#   bin/dev-site.sh wp ...   run a WP-CLI command against the site
#   bin/dev-site.sh status   show the containers, volumes and network this script created
#   bin/dev-site.sh down     remove the containers, volumes and network (images are kept)
#   bin/dev-site.sh clean    down, then also remove the local state directory
#
# The site listens on 127.0.0.1 only. Everything created is labelled so that
# "down" removes exactly what "up" made and nothing else.
#
# The themes under tests/fixtures/themes are copied into the site. They are
# written so that every way of loading a file - and of not loading one -
# happens somewhere, and the tests check the tree against them.
#
set -euo pipefail

SLUG="takumi-template-tree"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# Set TKTEMPLATETREE_DEV_INSTANCE (and another TKTEMPLATETREE_DEV_PORT) to run a
# second site next to the first, for example one per WordPress version.
INSTANCE="${TKTEMPLATETREE_DEV_INSTANCE:-main}"
NAME="ttt-dev"
STATE="${XDG_STATE_HOME:-${HOME}/.local/state}/${SLUG}-dev-site"
if [[ "${INSTANCE}" != main ]]; then
	NAME+="-${INSTANCE}"
	STATE+="-${INSTANCE}"
fi
PORT="${TKTEMPLATETREE_DEV_PORT:-18086}"
URL="http://127.0.0.1:${PORT}"

LABELS=(--label "moriyama.test=${SLUG}" --label "moriyama.instance=${INSTANCE}")
MINE=(--filter "label=moriyama.test=${SLUG}" --filter "label=moriyama.instance=${INSTANCE}")
NET="${NAME}-net"
DB="${NAME}-db"
WP="${NAME}-wp"
DB_VOL="${NAME}-db-data"
WP_VOL="${NAME}-wp-html"

DB_IMAGE="mysql:8.0"
# Set TKTEMPLATETREE_WP_IMAGE to try another WordPress, for example
# wordpress:6.3-php8.2-apache for the oldest version the plugin supports.
WP_IMAGE="${TKTEMPLATETREE_WP_IMAGE:-wordpress:php8.3-apache}"
CLI_IMAGE="wordpress:cli-php8.3"

DOCROOT="/var/www/html"

log() { printf '==> %s\n' "$*"; }
die() { printf 'error: %s\n' "$*" >&2; exit 1; }

secret() {
	local file="${STATE}/$1"
	if [[ ! -s "${file}" ]]; then
		mkdir -p "${STATE}"
		chmod 700 "${STATE}"
		head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24 > "${file}"
		chmod 600 "${file}"
	fi
	cat "${file}"
}

db_env() {
	printf -- '-e\nWORDPRESS_DB_HOST=%s\n-e\nWORDPRESS_DB_NAME=wordpress\n-e\nWORDPRESS_DB_USER=wp\n-e\nWORDPRESS_DB_PASSWORD=%s\n' \
		"${DB}" "$(secret db-password)"
}

# WP-CLI shares the WordPress container's network namespace, so
# 127.0.0.1:${PORT} is Apache for it too.
wp_cli() {
	local -a env
	mapfile -t env < <(db_env)
	docker run --rm -i \
		"${LABELS[@]}" \
		--network "container:${WP}" \
		--volumes-from "${WP}" \
		--user 33:33 \
		--cap-drop ALL \
		--security-opt no-new-privileges \
		--pids-limit 256 \
		--memory 512m \
		-e HOME=/tmp \
		"${env[@]}" \
		"${CLI_IMAGE}" wp "$@"
}

in_wp() { docker exec "${WP}" "$@"; }

# Copy a host directory into the container, owned by www-data.
push_dir() {
	local src="$1" dest="$2"
	in_wp rm -rf "${dest}"
	in_wp mkdir -p "${dest}"
	tar -C "${src}" -cf - . | docker exec -i "${WP}" tar -C "${dest}" -xf -
	in_wp chown -R www-data:www-data "${dest}"
}

require_site() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
}

deploy() {
	require_site
	local stage="${STATE}/stage/${SLUG}" theme
	rm -rf "${stage}"
	mkdir -p "${stage}"
	rsync -a \
		--exclude '.git' --exclude '.gitignore' --exclude 'bin/' --exclude 'tests/' --exclude 'docs/' \
		--exclude 'dist/' --exclude '*.md' --exclude 'languages/*.po' --exclude 'languages/*.mo' \
		--exclude 'node_modules/' --exclude 'package.json' --exclude 'package-lock.json' \
		"${ROOT}/" "${stage}/"
	push_dir "${stage}" "${DOCROOT}/wp-content/plugins/${SLUG}"

	for theme in "${ROOT}"/tests/fixtures/themes/*/; do
		push_dir "${theme}" "${DOCROOT}/wp-content/themes/$(basename "${theme}")"
	done

	in_wp mkdir -p "${DOCROOT}/wp-content/mu-plugins"
	docker cp -q "${ROOT}/tests/fixtures/ttt-test-helper.php" "${WP}:${DOCROOT}/wp-content/mu-plugins/ttt-test-helper.php"
	push_dir "${ROOT}/tests/fixtures/ttt-test-templates" "${DOCROOT}/wp-content/mu-plugins/ttt-test-templates"
	in_wp chown -R www-data:www-data "${DOCROOT}/wp-content/mu-plugins"

	log "Deployed $(git -C "${ROOT}" rev-parse --short HEAD 2>/dev/null || echo 'the working tree')"
}

wait_for_db() {
	local i
	for i in $(seq 1 60); do
		if docker exec "${DB}" mysqladmin ping -h 127.0.0.1 -uwp -p"$(secret db-password)" --silent >/dev/null 2>&1; then
			return 0
		fi
		sleep 2
	done
	die "MySQL did not become ready; see: docker logs ${DB}"
}

cmd_up() {
	mkdir -p "${STATE}"
	chmod 700 "${STATE}"

	docker network inspect "${NET}" >/dev/null 2>&1 || docker network create "${LABELS[@]}" "${NET}" >/dev/null
	docker volume inspect "${DB_VOL}" >/dev/null 2>&1 || docker volume create "${LABELS[@]}" "${DB_VOL}" >/dev/null
	docker volume inspect "${WP_VOL}" >/dev/null 2>&1 || docker volume create "${LABELS[@]}" "${WP_VOL}" >/dev/null

	if ! docker container inspect "${DB}" >/dev/null 2>&1; then
		log "Starting MySQL"
		docker run -d --name "${DB}" \
			"${LABELS[@]}" \
			--network "${NET}" \
			-v "${DB_VOL}:/var/lib/mysql" \
			--cap-drop ALL \
			--cap-add CHOWN --cap-add SETUID --cap-add SETGID --cap-add DAC_OVERRIDE --cap-add FOWNER \
			--security-opt no-new-privileges \
			--pids-limit 512 \
			--memory 1g \
			-e MYSQL_RANDOM_ROOT_PASSWORD=yes \
			-e MYSQL_DATABASE=wordpress \
			-e MYSQL_USER=wp \
			-e MYSQL_PASSWORD="$(secret db-password)" \
			"${DB_IMAGE}" >/dev/null
	fi
	wait_for_db

	if ! docker container inspect "${WP}" >/dev/null 2>&1; then
		log "Starting WordPress on ${URL}"
		local -a env
		mapfile -t env < <(db_env)
		# Apache listens on the published port inside the container too, so the
		# site has one address from the host and from WP-CLI. Automatic updates
		# are off: the site must stay the version its image says it is.
		docker run -d --name "${WP}" \
			"${LABELS[@]}" \
			--network "${NET}" \
			-p "127.0.0.1:${PORT}:${PORT}" \
			-v "${WP_VOL}:${DOCROOT}" \
			--cap-drop ALL \
			--cap-add CHOWN --cap-add SETUID --cap-add SETGID --cap-add DAC_OVERRIDE --cap-add FOWNER \
			--cap-add NET_BIND_SERVICE --cap-add KILL \
			--security-opt no-new-privileges \
			--pids-limit 512 \
			--memory 1g \
			"${env[@]}" \
			-e WORDPRESS_DEBUG=1 \
			-e WORDPRESS_CONFIG_EXTRA="define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false ); define( 'WP_ENVIRONMENT_TYPE', 'local' ); define( 'AUTOMATIC_UPDATER_DISABLED', true );" \
			--entrypoint bash \
			"${WP_IMAGE}" -c "echo 'Listen ${PORT}' >> /etc/apache2/ports.conf && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:*>/' /etc/apache2/sites-enabled/000-default.conf && exec docker-entrypoint.sh apache2-foreground" >/dev/null
	fi

	local i
	for i in $(seq 1 60); do
		in_wp test -f "${DOCROOT}/wp-config.php" 2>/dev/null && break
		sleep 1
	done

	if ! wp_cli core is-installed >/dev/null 2>&1; then
		log "Installing WordPress"
		wp_cli core install \
			--url="${URL}" \
			--title="Template Tree dev" \
			--admin_user=admin \
			--admin_password="$(secret admin-password)" \
			--admin_email=admin@example.com \
			--skip-email >/dev/null
		wp_cli rewrite structure '/%postname%/' >/dev/null
		wp_cli plugin delete akismet hello >/dev/null 2>&1 || true
	fi

	deploy
	wp_cli plugin activate "${SLUG}" >/dev/null
	log "Ready: ${URL}/  (user: admin, password in ${STATE}/admin-password)"
}

# --- tests -------------------------------------------------------------------

# The source reader has no need of WordPress, so it is tested on its own, on
# every PHP version there is an image for.
cmd_unit() {
	local image failed=0
	for image in "${CLI_IMAGE}" php:7.4-cli-alpine; do
		if ! docker image inspect "${image}" >/dev/null 2>&1; then
			echo "(no ${image} image here; skipped)"
			continue
		fi
		echo "Source reader on ${image}"
		docker run --rm \
			"${LABELS[@]}" \
			--network none \
			--cap-drop ALL \
			--security-opt no-new-privileges \
			--pids-limit 64 \
			--memory 256m \
			--user 33:33 \
			-v "${ROOT}/includes:/plugin/includes:ro" \
			-v "${ROOT}/tests:/plugin/tests:ro" \
			--entrypoint php \
			"${image}" /plugin/tests/scanner-test.php || failed=1
	done
	return "${failed}"
}

# Content the end-to-end tests expect. Safe to run again.
seed() {
	wp_cli eval '
		$make = function ( $slug, $type, $extra = array() ) {
			$found = get_page_by_path( $slug, OBJECT, $type );
			if ( $found ) {
				return $found->ID;
			}
			return wp_insert_post( array_merge( array( "post_name" => $slug, "post_title" => $slug, "post_content" => "Fixture.", "post_status" => "publish", "post_type" => $type ), $extra ) );
		};
		$make( "ttt-second", "post" );
		$make( "ttt-third", "post" );
		$make( "ttt-page", "page" );
		$wide = $make( "ttt-wide", "page" );
		update_post_meta( $wide, "_wp_page_template", "templates/wide.php" );
		foreach ( array( "ttt-subscriber" => "subscriber", "ttt-editor" => "editor" ) as $login => $role ) {
			if ( ! get_user_by( "login", $login ) ) {
				wp_insert_user( array( "user_login" => $login, "user_pass" => wp_generate_password( 24 ), "user_email" => $login . "@example.com", "role" => $role ) );
			}
		}
	' >/dev/null
	wp_cli user update ttt-subscriber --user_pass="$(secret subscriber-password)" --skip-email >/dev/null
	wp_cli user update ttt-editor --user_pass="$(secret editor-password)" --skip-email >/dev/null
}

cmd_test() {
	require_site
	deploy
	local failed=0

	cmd_unit || failed=1

	seed
	in_wp sh -c ": > ${DOCROOT}/wp-content/debug.log; chown www-data:www-data ${DOCROOT}/wp-content/debug.log"

	TTT_URL="${URL}" \
	TTT_ADMIN_PASSWORD="$(secret admin-password)" \
	TTT_SUBSCRIBER_PASSWORD="$(secret subscriber-password)" \
	TTT_EDITOR_PASSWORD="$(secret editor-password)" \
	TTT_WP="${BASH_SOURCE[0]}" \
		python3 -I "${ROOT}/tests/e2e.py" "$@" || failed=1

	cmd_ui || failed=1

	cmd_debuglog || failed=1
	return "${failed}"
}

# The panel, in a real browser. The browser runs here, not in a container.
cmd_ui() {
	require_site
	if [[ ! -d "${ROOT}/node_modules/playwright-core" ]]; then
		echo "(panel tests skipped: run \"npm install\" in ${ROOT} first)"
		return 0
	fi
	seed
	TTT_URL="${URL}" \
	TTT_ADMIN_PASSWORD="$(secret admin-password)" \
	TTT_WP="${BASH_SOURCE[0]}" \
		node "${ROOT}/tests/panel.mjs"
}

cmd_debuglog() {
	echo "PHP notices"
	local body
	body="$(in_wp cat "${DOCROOT}/wp-content/debug.log" 2>/dev/null || true)"
	if grep -i "${SLUG}\|tktemplatetree" <<<"${body}" >/dev/null; then
		echo "  FAIL  debug.log mentions the plugin:"
		grep -i "${SLUG}\|tktemplatetree" <<<"${body}" | head -20
		return 1
	fi
	echo "  ok    no notice or warning from the plugin in debug.log"
}

cmd_check() {
	require_site
	deploy
	local body failed=0
	echo "Plugin Check"
	if ! wp_cli plugin is-installed plugin-check; then
		wp_cli plugin install plugin-check >/dev/null
	fi
	wp_cli plugin activate plugin-check >/dev/null 2>&1 || true
	if body="$(wp_cli plugin check "${SLUG}" --format=table 2>&1)"; then
		if grep -qP '\tERROR\t' <<<"${body}"; then
			echo "  FAIL  Plugin Check reported errors:"
			failed=1
		else
			echo "  ok    Plugin Check found no errors"
		fi
		printf '%s\n' "${body}"
	else
		echo "  FAIL  Plugin Check failed to run:"
		printf '%s\n' "${body}"
		failed=1
	fi
	wp_cli plugin deactivate plugin-check >/dev/null 2>&1 || true
	cmd_debuglog || failed=1
	return "${failed}"
}

# WP-CLI's container has no writable folder of its own that outlives it, so
# the file is written inside wp-content and copied out.
cmd_pot() {
	require_site
	deploy
	wp_cli i18n make-pot "${DOCROOT}/wp-content/plugins/${SLUG}" "${DOCROOT}/wp-content/${SLUG}.pot" --slug="${SLUG}" --domain="${SLUG}" >/dev/null
	mkdir -p "${ROOT}/languages"
	docker cp -q "${WP}:${DOCROOT}/wp-content/${SLUG}.pot" "${ROOT}/languages/${SLUG}.pot"
	in_wp rm -f "${DOCROOT}/wp-content/${SLUG}.pot"
	log "Wrote languages/${SLUG}.pot ($(grep -c '^msgid ' "${ROOT}/languages/${SLUG}.pot") entries)"
}

# The pictures for the WordPress.org page, written to docs/wporg/.
cmd_shots() {
	require_site
	[[ -d "${ROOT}/node_modules/playwright-core" ]] || die "run \"npm install\" in ${ROOT} first"
	deploy
	wp_cli theme is-installed twentytwentyone || wp_cli theme install twentytwentyone >/dev/null
	push_dir "${ROOT}/bin/screenshots/riverside" "${DOCROOT}/wp-content/themes/riverside"
	wp_cli eval-file - < "${ROOT}/bin/screenshots/seed.php"
	TTT_URL="${URL}" \
	TTT_ADMIN_PASSWORD="$(secret admin-password)" \
	TTT_WP="${BASH_SOURCE[0]}" \
		node "${ROOT}/bin/screenshots/shoot.mjs"
}

cmd_status() {
	docker ps -a "${MINE[@]}" --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
	docker volume ls "${MINE[@]}" --format '{{.Name}}'
	docker network ls "${MINE[@]}" --format '{{.Name}}'
}

cmd_down() {
	local ids
	ids="$(docker ps -aq "${MINE[@]}")"
	[[ -n "${ids}" ]] && docker rm -f ${ids} >/dev/null
	ids="$(docker volume ls -q "${MINE[@]}")"
	[[ -n "${ids}" ]] && docker volume rm ${ids} >/dev/null
	ids="$(docker network ls -q "${MINE[@]}")"
	[[ -n "${ids}" ]] && docker network rm ${ids} >/dev/null
	log "Removed the dev site (images are kept)"
}

case "${1:-}" in
	up) cmd_up ;;
	deploy) deploy ;;
	test) shift; cmd_test "$@" ;;
	unit) cmd_unit ;;
	ui) deploy; cmd_ui ;;
	check) cmd_check ;;
	pot) cmd_pot ;;
	shots) cmd_shots ;;
	wp) shift; wp_cli "$@" ;;
	status) cmd_status ;;
	down) cmd_down ;;
	clean) cmd_down; rm -rf "${STATE}"; log "Removed ${STATE}" ;;
	*) sed -n '3,17p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
