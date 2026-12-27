<p align="center"><img src="assets/brand/edict-banner.png" alt="Edict: a CMS for one sovereign. Publish, moderate, rule." width="100%"></p>

# Edict

A small, opinionated, single-author CMS for websites on your own server.

One sovereign publishes; everyone else reads, votes and comments, at the sovereign's pleasure.

**Status:** in use on [Edict.NETWORKXXIII.de](https://edict.networkxxiii.de), and still changing.

## What it does

- A full-screen editor for articles and pages, with drafts, scheduled publishing, earlier versions and private preview links
- Pictures, galleries, sound, video, PDFs and downloads. Edict makes the right sizes and formats and removes hidden data such as the place a photo was taken
- Code blocks with syntax highlighting, quotes, tags, search and linked translations (German and English)
- Reader comments and votes, with sign-in through Google or Twitch and full control for the author: one click removes a comment
- Themes to switch between, with your own accent colour, logo and icon, or a theme you made yourself
- An admin account with password and authenticator app, or a passkey
- An Atom feed, and an HTTP API for writing articles from outside
- Nothing loaded from other servers: no trackers, no outside fonts or scripts

It is made for **one** author. There are no roles, no plugins and no page builder, and that is on purpose.

## Hosting it yourself

You need a server you control, with PHP 8.3 or 8.4, PostgreSQL and Apache. [docs/INSTALL.md](docs/INSTALL.md) takes you through it.

Edict is a personal project that you are welcome to use. It comes without support: issues may stay unanswered, and features follow what the author needs.

## Documentation

| | |
|---|---|
| [INSTALL.md](docs/INSTALL.md) | Installing, updating and backing up your own Edict |
| [THEMES.md](docs/THEMES.md) | Making a theme of your own |
| [API.md](docs/API.md) | Writing articles from outside |
| [BACKUP.md](docs/BACKUP.md) | Exporting and restoring |
| [DEVELOPMENT.md](docs/DEVELOPMENT.md) | Working on Edict |
| [CONCEPT.md](docs/CONCEPT.md) | Why Edict is the way it is |
| [DEPLOY.md](docs/DEPLOY.md) | How the author's own site is deployed |

## Licence

The code is under the [BSD 2-Clause licence](LICENSE).

The licence doesn't cover names and logos. The NETWORK XXIII name and marks belong to NETWORK XXIII, and the Google and Twitch marks to their owners; they are here to identify those services. The fonts in the themes are under the SIL Open Font License.
