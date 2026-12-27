#!/bin/sh
# Runs a built release behind a real Apache and php-fpm with the files self-hosters copy,
# deploy/examples/apache.conf and php-fpm.conf. Only their paths, ports and users change.
# Needs Linux with apache2 and php-fpm, as on GitHub's runners.
# Usage: tests/deploy/webserver_test.sh <tarball> <database url>
set -eu

tarball=$(realpath "${1:?tarball}")
database=${2:?database url}
examples=$(cd "$(dirname "$0")/../../deploy/examples" && pwd)
http=18080
https=18443

work=$(mktemp -d)
fpm_pid=
apache_pid=
cleanup() {
    [ -z "$apache_pid" ] || kill "$apache_pid" 2>/dev/null || true
    [ -z "$fpm_pid" ] || kill "$fpm_pid" 2>/dev/null || true
    chmod -R u+w "$work" 2>/dev/null || true
    rm -rf "$work"
}
trap cleanup EXIT

fail() {
    echo "webserver: FAILED: $*" >&2
    tail -n 30 "$work/apache.log" "$work/fpm.log" >&2 2>/dev/null || true
    exit 1
}

PATH=$PATH:/usr/sbin
fpm=$(command -v "php-fpm$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')" || command -v php-fpm) || fail "php-fpm is not installed"
apache=$(command -v apache2) || fail "apache2 is not installed"
modules=/usr/lib/apache2/modules

# The release, set up as the guide says.
mkdir -p "$work/current" "$work/data"
chmod 755 "$work"
tar -xzf "$tarball" -C "$work/current"
echo webserver-test >"$work/current/RELEASE"
cat >"$work/current/.env" <<EOF
APP_ENV=production
APP_URL=https://localhost:$https
APP_SECRET=$(printf '0123456789abcdef%.0s' 1 2 3 4)
DATABASE_URL=$database
DATA_DIR=$work/data
MEDIA_MIN_FREE_BYTES=0
EOF
php "$work/current/bin/edict" cache:warmup
php "$work/current/bin/edict" migrate

# php-fpm with the example pool, minus the users, which only root can switch to.
sed -e '/^user = /d' -e '/^group = /d' -e '/^listen\.owner = /d' -e '/^listen\.group = /d' \
    -e "s|/run/php/edict.sock|$work/edict.sock|" "$examples/php-fpm.conf" >"$work/pool.conf"
printf '[global]\nerror_log = %s\ninclude = %s\n' "$work/fpm.log" "$work/pool.conf" >"$work/fpm.conf"
"$fpm" -F -y "$work/fpm.conf" >/dev/null 2>&1 &
fpm_pid=$!

# Apache with the example site. Only the modules Debian enables by itself and the three the guide adds.
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext subjectAltName=DNS:localhost \
    -keyout "$work/key.pem" -out "$work/cert.pem" 2>/dev/null
sed -e "s|^Define EDICT_HOST .*|Define EDICT_HOST localhost|" \
    -e "s|^Define EDICT_CODE .*|Define EDICT_CODE $work/current|" \
    -e "s|^Define EDICT_DATA .*|Define EDICT_DATA $work/data|" \
    -e "s|^Define EDICT_SOCKET .*|Define EDICT_SOCKET $work/edict.sock|" \
    -e "s|\*:80>|*:$http>|" -e "s|\*:443>|*:$https>|" \
    -e "s|/etc/letsencrypt/live/.*/fullchain.pem|$work/cert.pem|" \
    -e "s|/etc/letsencrypt/live/.*/privkey.pem|$work/key.pem|" "$examples/apache.conf" >"$work/site.conf"
{
    echo "ServerRoot $work"
    echo "ServerName localhost"
    echo "PidFile $work/apache.pid"
    echo "ErrorLog $work/apache.log"
    echo "Listen 127.0.0.1:$http"
    echo "Listen 127.0.0.1:$https https"
    for module in mpm_event authz_core dir alias mime setenvif socache_shmcb ssl headers proxy proxy_fcgi; do
        echo "LoadModule ${module}_module $modules/mod_$module.so"
    done
    echo "TypesConfig /etc/mime.types"
    # As in Debian's apache2.conf: closed unless a site opens it.
    printf '<Directory />\n\tOptions FollowSymLinks\n\tAllowOverride None\n\tRequire all denied\n</Directory>\n'
    echo "Include $work/site.conf"
} >"$work/apache.conf"
"$apache" -t -f "$work/apache.conf" 2>"$work/apache.log" || fail "Apache refuses the example"
"$apache" -DFOREGROUND -f "$work/apache.conf" 2>>"$work/apache.log" &
apache_pid=$!

site=https://localhost:$https
get() { curl -sS --cacert "$work/cert.pem" --max-time 20 "$@"; }
status() { get -o /dev/null -w '%{http_code}' "$@"; }
# The value of a response header, one line per time it was sent.
header() {
    name=$1
    shift
    get -D - -o /dev/null "$@" | tr -d '\r' | sed -n "s/^$name: //Ip"
}
is() { [ "$2" = "$3" ] || fail "$1: expected '$3', got '$2'"; }

tries=0
until [ "$(status "$site/healthz" 2>/dev/null)" = 200 ]; do
    tries=$((tries + 1))
    [ "$tries" -lt 20 ] || fail "/healthz never answered: $(get "$site/healthz" || true)"
    sleep 1
done

# Pages, and the headers each of them carries.
get "$site/healthz" | grep -q '"release":"webserver-test"' || fail "health: $(get "$site/healthz")"
get "$site/" | grep -q 'class="site-title"' || fail "home page"
is "an address without a file" "$(status "$site/archive")" 200
is "an unknown address" "$(status "$site/no-such-page")" 404
get "$site/no-such-page" | grep -q 'class="site-title"' || fail "a 404 is Edict's own page"
is "stylesheet" "$(header content-type "$site/assets/site.css" | cut -d';' -f1)" text/css
is "nosniff, once" "$(header x-content-type-options "$site/")" nosniff
is "nosniff on files" "$(header x-content-type-options "$site/assets/site.css")" nosniff
is "framing" "$(header x-frame-options "$site/")" SAMEORIGIN
is "HSTS" "$(header strict-transport-security "$site/")" "max-age=31536000"
header content-security-policy "$site/" | grep -q "script-src 'self'" || fail "the page's own policy"

# Plain HTTP only redirects, except for renewing the certificate.
is "redirect" "$(header location "http://localhost:$http/archive?page=2")" "https://localhost/archive?page=2"
[ "$(status "http://localhost:$http/.well-known/acme-challenge/x")" != 301 ] || fail "certificate renewal is redirected"

# The code and the settings stay out of reach.
for path in /.env /../.env /%2e%2e/.env /composer.json /vendor/autoload.php /bin/edict; do
    code=$(status --path-as-is "$site$path")
    case $code in 400 | 403 | 404) ;; *) fail "$path answers $code" ;; esac
done

# Uploads: served as data, never run.
hash=$(printf 'a%.0s' $(seq 64))
media=$work/data/media/aa/aa
mkdir -p "$media" "$work/data/private/aa/aa"
echo original >"$work/data/private/aa/aa/$hash"
for name in full.avif full.webp full.jpg audio.m4a video.mp4 file.pdf file.zip file.bin; do
    echo 0123456789 >"$media/$hash-$name"
done
# Edict never stores these two. The rules must hold even so.
echo '<?php echo "it", "ran"; ?>' >"$media/$hash-file.php"
echo '<script>alert(1)</script>' >"$media/$hash-file.html"
ln -s "$work/current/.env" "$media/$hash-link.jpg"
url=$site/media/aa/aa/$hash

for pair in full.avif=image/avif full.webp=image/webp full.jpg=image/jpeg audio.m4a=audio/mp4 video.mp4=video/mp4 file.pdf=application/pdf; do
    is "${pair%=*}" "$(header content-type "$url-${pair%=*}")" "${pair#*=}"
    is "${pair%=*} opens in the page" "$(header content-disposition "$url-${pair%=*}")" ""
done
for name in file.zip file.bin file.php file.html; do
    is "$name downloads" "$(header content-disposition "$url-$name")" attachment
done
for name in full.jpg file.zip file.html; do
    is "$name is sandboxed" "$(header content-security-policy "$url-$name")" "default-src 'none'; sandbox"
    is "$name isn't guessed at" "$(header x-content-type-options "$url-$name")" nosniff
done
is "a PDF opens, without scripts" "$(header content-security-policy "$url-file.pdf")" "default-src 'none'"
is "caching" "$(header cache-control "$url-full.jpg")" "public, max-age=31536000, immutable"
is "seeking in a video" "$(status -r 0-3 "$url-video.mp4")" 206
get "$url-file.php" | grep -q '<?php' || fail "PHP runs in the media folder"
is "a link out of the folder" "$(status "$url-link.jpg")" 403
is "a missing file" "$(status "$url-none.jpg")" 404
for path in /media/ /media/aa/ "/media/../private/aa/aa/$hash" "/media/%2e%2e/private/aa/aa/$hash" "/private/aa/aa/$hash"; do
    code=$(status --path-as-is "$site$path")
    case $code in 400 | 403 | 404) ;; *) fail "$path answers $code" ;; esac
done

# A picture of 15 MB gets through to Edict, which then asks for the token.
head -c 15000000 /dev/zero >"$work/large"
is "a large upload" "$(status -X POST -H 'Expect:' -H 'Content-Type: image/png' --data-binary "@$work/large" "$site/api/images?name=x.png")" 401

if grep -qiE 'PHP (warning|fatal|deprecated)' "$work/apache.log" "$work/fpm.log"; then
    fail "problems in the logs"
fi

echo 'webserver: OK'
