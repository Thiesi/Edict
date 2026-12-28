# Installing Edict on your own server

This guide sets up Edict on a Linux server you control, with Apache. Plan about an hour if you have run a web server before. The commands are for Debian 13 and Ubuntu 24.04, as root.

Edict comes as it is, without support (see [LICENSE](../LICENSE)). You run it, so you also take care of its updates, its backups and the legal pages your country asks for.

How Edict's own site is deployed is described in [DEPLOY.md](DEPLOY.md). You don't need that here.

## What you need

- A server with root access, and a domain name that points to it. Shared hosting usually doesn't work: Edict needs PostgreSQL, a job every minute and its own web server rules.
- **PHP 8.3 or 8.4** with `mbstring`, `openssl`, `iconv`, `pdo` and `pdo_pgsql`, as php-fpm and on the command line, both the same version.
- **PostgreSQL 16 or newer.** The tests run on 16.
- **Apache 2.4.** Other web servers can work, but you would have to translate the rules in [`deploy/examples/apache.conf`](../deploy/examples/apache.conf) yourself. Those for `/media/` protect your readers, so take care with them.
- **HTTPS.** Signing in doesn't work without it.
- **libvips** and **ffmpeg** for pictures, sound and video.
- More than 5 GB of free disk space. Edict refuses uploads when less would be left (`MEDIA_MIN_FREE_BYTES`).

## 1. Packages

```sh
apt install apache2 certbot postgresql php-fpm php-cli php-pgsql php-mbstring php-zip libvips-tools ffmpeg
a2enmod ssl headers proxy_fcgi
php -v    # must say 8.3 or 8.4
```

## 2. A user and the folders

```sh
adduser --system --group --home /srv/edict-data --no-create-home edict
install -d -m 0755 /srv/edict /srv/edict/releases
install -d -m 0755 -o edict -g edict /srv/edict-data
```

- `/srv/edict` holds the code. It belongs to root, so the website can't change its own program.
- `/srv/edict-data` holds the uploads. Edict creates the folders in it; the untouched originals are readable for Edict only.

## 3. The database

```sh
openssl rand -hex 24                               # a password: letters and digits only
sudo -u postgres createuser --pwprompt edict       # paste it here
sudo -u postgres createdb --owner=edict edict
```

## 4. The settings

Create `/srv/edict/env`:

```sh
APP_ENV=production
APP_URL=https://blog.example.org
APP_SECRET=
DATABASE_URL=pgsql://edict:PASSWORD@127.0.0.1:5432/edict
DATA_DIR=/srv/edict-data
```

Put the output of `openssl rand -hex 32` after `APP_SECRET=`, and your database password in place of `PASSWORD`. Then:

```sh
chown root:edict /srv/edict/env
chmod 0640 /srv/edict/env
```

Keep a copy of `APP_SECRET` somewhere safe. Without it, your authenticator app stops working for Edict.

Everything else is optional and explained in [`.env.example`](../.env.example): sign-in for readers, mail and media limits.

## 5. Edict itself

Download the [newest release](https://github.com/Thiesi/Edict/releases/latest) and check that it arrived whole:

```sh
curl -fLO https://github.com/Thiesi/Edict/releases/latest/download/edict.tar.gz
curl -fLO https://github.com/Thiesi/Edict/releases/latest/download/SHA256SUMS
sha256sum -c SHA256SUMS
```

Then, as root:

```sh
umask 022
release=/srv/edict/releases/$(date +%Y-%m-%d)
mkdir "$release"
tar -xzf edict.tar.gz -C "$release" --no-same-owner
basename "$release" >"$release/RELEASE"
ln -s /srv/edict/env "$release/.env"

php "$release/bin/edict" cache:warmup
sudo -u edict php "$release/bin/edict" migrate
ln -sfn "$release" /srv/edict/current
```

`cache:warmup` prepares the page templates, `migrate` creates the tables, and the last line makes this release the live one.

## 6. The web server

Get a certificate first, while Apache still shows its default page:

```sh
certbot certonly --webroot -w /var/www/html -d blog.example.org --deploy-hook "systemctl reload apache2"
```

Copy the three example files from `/srv/edict/current/deploy/examples` ([also here](../deploy/examples)):

| File | To |
|---|---|
| `php-fpm.conf` | `/etc/php/<version>/fpm/pool.d/edict.conf` |
| `apache.conf` | `/etc/apache2/sites-available/edict.conf` |
| `crontab` | `/etc/cron.d/edict` |

In `apache.conf`, change `EDICT_HOST` to your domain name. The other paths match this guide. Then:

```sh
systemctl restart php8.4-fpm      # your version
a2dissite 000-default
a2ensite edict
apachectl configtest && systemctl reload apache2
```

Check `https://blog.example.org/healthz`. It should answer `"status":"ok"` with `"database":"ok"` and `"templates":"ok"`.

**Behind another proxy or a CDN,** Edict sees the proxy's address for every visitor. Its brakes on password guessing count failures per address, so one attacker could lock everybody out. Set up Apache's `mod_remoteip` for your proxy's addresses.

## 7. Your account

```sh
sudo -u edict php /srv/edict/current/bin/edict admin:create <username>
```

It asks for a password and shows a QR code for your authenticator app. Then sign in at `https://blog.example.org/admin/login`.

- **Your account** (`/account`): choose a display name first. Your comments show it, and until you change it, it is your username.
- **Site** (`/admin/site`): the site's name, menu and footer, and links to your imprint and privacy pages.
- **Passkeys** (`/admin/passkeys`): sign in without the password next time.
- **Themes**: pick a look, and add your own accent colour, logo and icon.

If you ever lock yourself out, `sudo -u edict php /srv/edict/current/bin/edict admin:reset` gives you a new password and authenticator code.

## Optional

**Reader sign-in.** Comments and votes need a signed-in reader, through Google, Twitch or both. Register an app with [Google](https://console.cloud.google.com/apis/credentials) or [Twitch](https://dev.twitch.tv/console/apps), with this redirect address, all in lower case:

```
https://blog.example.org/auth/google/callback
https://blog.example.org/auth/twitch/callback
```

Put the app's ID and secret into `/srv/edict/env`. The buttons appear once both values are there; without any, Edict is a site people can only read. (The third provider in the settings, NETWORK XXIII, is the author's own network and not open to other sites.)

**A theme of your own.** [THEMES.md](THEMES.md) describes how to make one and upload it. This is what the `php-zip` package is for.

**Mail.** Edict can mail you about new comments and about changes to your admin account. It uses the server's `sendmail`. Set `MAIL_FROM` to a real mailbox and your own address under *Your account*.

**Writing from outside.** [API.md](API.md) describes the HTTP API for articles.

**Building it yourself.** Instead of downloading a release, you can build one on any Linux machine with Git, PHP, [Composer 2](https://getcomposer.org/) and [Node.js](https://nodejs.org/) 24:

```sh
git clone https://github.com/Thiesi/Edict.git
cd Edict
sh scripts/build-release.sh "$(git rev-parse HEAD)"
```

The result is `.scratch/release/edict-<commit>.tar.gz`.

## Updating

Read what changed on the [releases page](https://github.com/Thiesi/Edict/releases), back up the database, and repeat step 5 with a new folder name. Then restart php-fpm, so that it lets go of the old code:

```sh
systemctl restart php8.4-fpm
```

If something is wrong, point `current` back to the previous folder and restart php-fpm again. This brings back the old code but not the old database: every release's tables also work with the release before it, not with older ones. So update step by step if you are far behind, and keep the previous release until you are sure.

## Changing the address

Set `APP_URL` to the new address and `FEED_ID_BASE` to the old one, spelled exactly as it was:

```sh
APP_URL=https://blog.example.org
FEED_ID_BASE=https://old.example.org
```

Feed readers recognise articles by an id that contains the address. `FEED_ID_BASE` keeps those ids, so readers don't show every article as new. Leave it at the first address if you move again.

With a new host name, also register the new redirect addresses for reader sign-in, and add your passkeys again: they belong to the old name.

## Backups

Three things make up your site:

1. the database: `sudo -u postgres pg_dump -Fc edict >edict.dump`
2. the uploads: `/srv/edict-data`
3. the settings: `/srv/edict/env`

Keep copies on another machine, and try restoring them once. The dashboard can also export all articles and settings as one file; [BACKUP.md](BACKUP.md) says what is in it and how to restore it.

## When something doesn't work

| What you see | Look here |
|---|---|
| Apache's "Service Unavailable" | Is php-fpm running, and does `EDICT_SOCKET` match `listen` in the pool? |
| `"templates":"unavailable"` in `/healthz` | `php` on the command line has another version than php-fpm, or `cache:warmup` didn't run |
| `"database":"unavailable"` | `DATABASE_URL`, and whether PostgreSQL runs |
| "Please reload the form" on every form | `APP_URL` isn't the address in your browser |
| Pictures stay on "processing" | Does the job in `/etc/cron.d/edict` run? Start `sudo -u edict php /srv/edict/current/bin/edict worker` yourself and see what it says |
| Anything else | `/var/log/apache2/error.log` and php-fpm's log in `/var/log/` |
