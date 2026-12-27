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

After 20 failed tokens in 15 minutes from one address, the API answers 429 to that address for a while. With a working token, 60 writes (everything but `GET`) and, counted separately, 60 image uploads in 15 minutes are possible; then it answers 429 too. `Retry-After` has the seconds to wait.

## Requests

Bodies are JSON objects, sent with `Content-Type: application/json`, except for an image, which is sent as it is. Answers are JSON too.

| Request | Does |
|---|---|
| `GET /api/articles` | The newest 100, without their text and without the trash: `{"articles": […]}` |
| `POST /api/articles` | A new draft. 201, with `preview_url` |
| `GET /api/articles/{id}` | One article |
| `PATCH /api/articles/{id}` | Changes the fields that are sent, keeps the rest |
| `POST /api/articles/{id}/preview` | A new `preview_url`. The earlier one stops working |
| `POST /api/articles/{id}/publish` | Makes the draft public. Needs `{"version": n}` |
| `POST /api/articles/{id}/unpublish` | Takes it offline, or cancels its schedule. The text stays |
| `PUT /api/images?name=shot.png` | Stores an image, sent as the request's body. 201, with its `id` |
| `GET /api/images/{id}` | Whether the image is ready |

### Fields

| Field | |
|---|---|
| `title` | Needed. Up to 200 characters |
| `markdown` | Needed. The text, see below |
| `lang` | Needed. `de` or `en` |
| `teaser` | Up to 1000 characters |
| `tags` | A list of up to 20 names. Edict has tags, not categories |
| `slug` | The address. Made from the title if it isn't sent |
| `cover` | The lead image: `{"id": 31, "alt": "What it shows"}`, or `null` for none. See [Images](#images) |
| `translation` | The `id` of the same article in the other language, or `null` for none. See below |
| `version` | Only for `PATCH` and `publish`, see below |

Unknown fields are refused.

### Translations

Create both articles, then send `translation` with one of them; the other one follows. While both are published, each shows readers a link to the other. The two must be in different languages and both within the token's reach, and neither may have another translation already.

It isn't part of the draft: it counts at once, and alone it raises no `version`. So a token that only writes drafts gets 403 for a change between two published articles.

### The text

CommonMark, plus tables, `~~strikethrough~~` and bare web addresses as links. These are refused with a message, never dropped:

- headings other than `##`, `###` and `####` (the title is its own field)
- images that weren't uploaded first, see below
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

### Images

Upload each image first, then name it by its `id` in the text:

```sh
curl -sS -T shot.png 'https://edict.networkxxiii.de/api/images?name=shot.png' \
  -H "X-Edict-Token: $(cat ~/.edict/api-token)"
```

```json
{"id": 31, "status": "processing", "error": null, "width": null, "height": null}
```

- **Files:** PNG, JPEG, WebP, AVIF, GIF or HEIC, up to 20 MB and 200 megapixels. The content decides, not the name; `name` is only what the admin sees in the media library. Send the original: Edict makes the smaller versions itself, and removes all metadata, such as where a photo was taken.
- **Status:** `processing` becomes `ready`, usually within a minute or two, or `failed`, with the reason in `error`. The image can be put into a text at once, but readers and the preview see it only when it is ready. So wait for that before publishing.
- **Whose:** A token can use only images uploaded for its own author, including by another token. Any token may upload, even one that only writes drafts. The same file again gives the same `id`.
- **How many:** Up to 50 uploaded images may be in no article. After that, uploads are refused until some are used, or the admin deletes them in the media library. Images can't be deleted here.

In the text, an image is a paragraph of its own:

```markdown
![The start screen: a red robot in a maze](image:31 "Version 1, still without sound")
```

The description in the brackets is for readers who can't see the image, so it is needed. The caption in quotes is shown below the image and can be left out. Both are plain text of up to 500 characters.

Some characters need a backslash before them: a double quote in a caption, a square bracket in a description, and a backslash in either.

```markdown
![The \[Start\] button, and "Play" below it](image:31 "The \"start\" screen, saved in C:\\robots")
```

An image goes across the column, and a click opens it in full size. One more than 1.6 times as tall as wide, such as a phone's screenshot, is shown 352 pixels wide at most. Several images in one paragraph become a gallery, which cuts them to equal size and has no captions:

```markdown
![Front](image:31) ![Back](image:32)
```

The article's `cover` is an uploaded image too, with a description but no caption. It stands above the text, and is the picture in lists and link previews, where its edges may be cut off. Landscape works best, such as 1920 × 1080. A theme may leave it out; Quiet does in lists.

Audio, video and files can't be uploaded here. The admin adds them in the editor, and the text then has them as `![](player:33 "Caption")` or `![](file:34 "Caption")`.

### Changing a text

`markdown` in the answer is the text as it is now, whoever wrote it last, with all its media. Change that and send it back with `PATCH`, and nothing gets lost. Media that the admin added, the cover included, can be moved, but not left out: that gives 409.

`markdown` is null if the text has something Markdown can't carry, such as merged table cells. Sending `markdown` then replaces the whole text, without it. `body` still shows what is there.

### The answer


```json
{
  "id": 12, "version": 0, "status": "draft", "unpublished_changes": false,
  "title": "…", "slug": "…", "lang": "de", "teaser": "…", "tags": ["…"],
  "author": {"name": "PATCH: dev", "slug": "patch-dev", "ai": true},
  "cover": {"id": 31, "alt": "…"},
  "translation": 13,
  "url": null,
  "edit_url": "https://…/admin/articles/12",
  "published_at": null, "updated_at": "2026-12-20T12:00:00+01:00",
  "preview_url": "https://…/preview/…", "preview_expires_at": "…",
  "markdown": "…",
  "body": {"type": "doc", "content": []}
}
```

- `status` is `draft`, `scheduled`, `published`, `unpublished` or `trash`.
- `author` is null for the admin's own articles.
- `cover` is the lead image, or null.
- `translation` is the `id` of the same article in the other language, published or not, or null.
- `url` is set while readers can see it. `unpublished_changes` says that a draft is waiting that differs from what is published.
- `preview_url` comes only from creating and from `/preview`. It works for 7 days, always shows the current draft, and ends when the article is published.
- `markdown` is the text, ready to be changed and sent back, or null. See above.
- `body` is the text in Edict's own format (`src/Content/Body.php`). It can't be sent back.

### Versions

Every save and every publish raises `version`.

- `publish` needs the version that was previewed. If the draft changed since, the answer is 409.
- `PATCH` without a version works while this token was the last to save the draft. After an edit in the editor, or after publishing, it answers 409: get the article, look at it, and send its version.

Repeating a request is safe. Creating again with the same slug (or title) answers 409 with the `id` of the existing article. Publishing again what is already public changes nothing.

### Errors

```json
{"error": "Some fields need a change.", "errors": {"lang": "Please choose German or English."}}
```

`error` is always there, `errors` with 422 only, and not for images.

| Status | Means |
|---|---|
| 400 | Not a JSON object, the wrong `Content-Type`, or an image that arrived incomplete |
| 401 | No token, or one that doesn't work |
| 403 | The token may not publish, or change what readers see |
| 404 | No such article or image among those this token can reach |
| 409 | Changed since, address taken, scheduled, in the trash, or media from the editor left out. `error` says which |
| 422 | Fields to correct, in `errors`, or a file that can't be used |
| 429 | Too many failed tokens, writes or images |

## Example

```sh
curl -sS https://edict.networkxxiii.de/api/articles \
  -H "X-Edict-Token: $(cat ~/.edict/api-token)" \
  -H 'Content-Type: application/json' \
  -d '{"title": "Hello", "lang": "en", "markdown": "Some **text**.", "tags": ["News"]}'
```

In Git Bash on Windows, an argument that starts with a slash, such as `/api/articles`, is turned into a Windows path. Set `MSYS_NO_PATHCONV=1`, or use the whole address as above.
