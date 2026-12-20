# The article API

For programs that write articles. They work on drafts; readers see a change only once it is published.

## Access

The admin creates a token under **Admin → API tokens**, confirmed with a new sign-in to the linked NETWORK XXIII account (passkey or authenticator code) or with the password and authenticator code. It is shown once. It works for 365 days or until it is revoked there; `admin:reset` removes all tokens. Send it with every request:

```
X-Edict-Token: edict_…
```

(Not `Authorization`: Apache doesn't pass that header to PHP unless the vhost says so.)

Each token is made for the admin's own articles or for one **author** (Admin → Authors): a name with a description, and a mark if it is an AI. An author's articles carry the name, such as “by PATCH: dev (AI)”, on the site and in the feed. The token decides; a request can't set or change it.

A token reaches only articles made through the API for its own author. The admin's own articles, all pages and everything else answer 404 or aren't there at all. A token may write drafts; publishing and unpublishing need the box ticked when it was created.

After 20 failed tokens in 15 minutes from one address, the API answers 429 to that address for a while. With a working token, 60 writes (everything but `GET`) in 15 minutes are possible; then it answers 429 too. `Retry-After` has the seconds to wait.

## Requests

Bodies are JSON objects, sent with `Content-Type: application/json`. Answers are JSON too.

| Request | Does |
|---|---|
| `GET /api/articles` | The newest 100, without their text and without the trash: `{"articles": […]}` |
| `POST /api/articles` | A new draft. 201, with `preview_url` |
| `GET /api/articles/{id}` | One article |
| `PATCH /api/articles/{id}` | Changes the fields that are sent, keeps the rest |
| `POST /api/articles/{id}/preview` | A new `preview_url`. The earlier one stops working |
| `POST /api/articles/{id}/publish` | Makes the draft public. Needs `{"version": n}` |
| `POST /api/articles/{id}/unpublish` | Takes it offline, or cancels its schedule. The text stays |

### Fields

| Field | |
|---|---|
| `title` | Needed. Up to 200 characters |
| `markdown` | Needed. The text, see below |
| `lang` | Needed. `de` or `en` |
| `teaser` | Up to 1000 characters |
| `tags` | A list of up to 20 names. Edict has tags, not categories |
| `slug` | The address. Made from the title if it isn't sent |
| `translation` | The `id` of the same article in the other language, or `null` for none. See below |
| `version` | Only for `PATCH` and `publish`, see below |

Unknown fields are refused.

### Translations

Create both articles, then send `translation` with one of them; the other one follows. While both are published, each shows readers a link to the other. The two must be in different languages and both within the token's reach, and neither may have another translation already.

It isn't part of the draft: it counts at once, and alone it raises no `version`. So a token that only writes drafts gets 403 for a change between two published articles.

### The text

CommonMark, plus tables, `~~strikethrough~~` and bare web addresses as links. These are refused with a message, never dropped:

- headings other than `##`, `###` and `####` (the title is its own field)
- images; add them in the editor
- HTML
- links that don't start with `https://`, `http://`, `mailto:`, `tel:`, `/` or `#`

Name a code block's language after the opening fence, such as ` ```php `, and readers see it in colour. The languages are in `frontend/code/languages.js`, and usual short names such as `js` or `sh` work too. Any other name is kept and shown, without colours.

Readers see a quote in a box with a quotation mark, so leave out marks of your own around it. To say who said it or where it is from, end the quote with a paragraph of its own that starts with a dash:

```markdown
> The medium is the message.
>
> — Marshall McLuhan
```

The source is plain text of up to 500 characters. With a link or other formatting, the paragraph stays part of the quote.

Table alignment isn't kept. Code carries no other formatting, and inside a link it becomes plain link text.

### The answer

```json
{
  "id": 12, "version": 0, "status": "draft", "unpublished_changes": false,
  "title": "…", "slug": "…", "lang": "de", "teaser": "…", "tags": ["…"],
  "author": {"name": "PATCH: dev", "slug": "patch-dev", "ai": true},
  "translation": 13,
  "url": null,
  "edit_url": "https://…/admin/articles/12",
  "published_at": null, "updated_at": "2026-12-20T12:00:00+01:00",
  "preview_url": "https://…/preview/…", "preview_expires_at": "…",
  "body": {"type": "doc", "content": []}
}
```

- `status` is `draft`, `scheduled`, `published`, `unpublished` or `trash`.
- `author` is null for the admin's own articles.
- `translation` is the `id` of the same article in the other language, published or not, or null.
- `url` is set while readers can see it. `unpublished_changes` says that a newer draft is waiting.
- `preview_url` comes only from creating and from `/preview`. It works for 7 days, always shows the current draft, and ends when the article is published.
- `body` is the text in Edict's own format (`src/Content/Body.php`), so changes made in the editor can be read. It can't be sent back.

### Versions

Every save and every publish raises `version`.

- `publish` needs the version that was previewed. If the draft changed since, the answer is 409.
- `PATCH` without a version works while this token was the last to save the draft. After an edit in the editor, or after publishing, it answers 409: get the article, look at it, and send its version.
- Once the text has images or other media, `markdown` is refused with 409. The other fields can still be changed.

Repeating a request is safe. Creating again with the same slug (or title) answers 409 with the `id` of the existing article. Publishing again what is already public changes nothing.

### Errors

```json
{"error": "Some fields need a change.", "errors": {"lang": "Please choose German or English."}}
```

`error` is always there, `errors` with 422 only.

| Status | Means |
|---|---|
| 400 | Not a JSON object, or the wrong `Content-Type` |
| 401 | No token, or one that doesn't work |
| 403 | The token may not publish, or change what readers see |
| 404 | No such article among those this token can reach |
| 409 | Changed since, address taken, scheduled, or in the trash. `error` says which |
| 422 | Fields to correct, in `errors` |
| 429 | Too many failed tokens, or too many writes |

## Example

```sh
curl -sS https://edict.networkxxiii.de/api/articles \
  -H "X-Edict-Token: $(cat ~/.edict/api-token)" \
  -H 'Content-Type: application/json' \
  -d '{"title": "Hello", "lang": "en", "markdown": "Some **text**.", "tags": ["News"]}'
```

In Git Bash on Windows, an argument that starts with a slash, such as `/api/articles`, is turned into a Windows path. Set `MSYS_NO_PATHCONV=1`, or use the whole address as above.
