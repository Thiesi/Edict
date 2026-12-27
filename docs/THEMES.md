# Making a theme

Edict's own themes are in [`themes/`](../themes). You can also upload a theme of your own, under *Themes* → *Add a theme*, for example one that makes Edict look like the rest of your website. It stays on your site: nothing about it has to become public code.

A theme is a look and nothing more. It has a stylesheet, fonts, a site icon and a mark for the header. It can't bring scripts or change what is on a page, and it can't load anything from another server.

**Only upload a theme from somebody you trust.** It can't run anything or send anything away, but a stylesheet can hide or rearrange any part of a page.

## The package

A ZIP of up to 2 MB, with these files at the top, not inside a folder:

| File | |
|---|---|
| `theme.json` | What the theme is called |
| `theme.css` | The stylesheet, up to 250 KB |
| `fonts/*.woff2` | Fonts, if you use any |
| `fonts/*.txt` | The fonts' licences. Needed as soon as there is a font: your site hands the font to every reader, and most licences ask for their text to go with it |
| `mark.svg` | A mark for the header |
| `favicon.svg`, `icon-192.png`, `apple-touch-icon.png` | A site icon: all three or none. The PNGs are 192 × 192 and 180 × 180 pixels |

Edict checks everything and lists every problem it finds. Nothing changes until a package passes. [`tests/fixtures/theme-harbour`](../tests/fixtures/theme-harbour) is a complete small one.

## `theme.json`

```json
{
    "format": 1,
    "id": "harbour",
    "name": "Harbour",
    "version": "2026.12.1",
    "about": "The Harbour Collective's look: night blue, with its lighthouse in the header.",
    "mark": {
        "href": "https://harbour.example/",
        "alt": "Harbour Collective",
        "width": 40,
        "height": 40,
        "home": "The Log"
    }
}
```

- `id`: lower-case letters, digits and hyphens. Uploading a package with the same `id` replaces the theme. Edict's own names are taken.
- `name`, `version`, `about`: shown to you in the theme picker. `about` may be left out.
- `mark`: goes with `mark.svg`, for a site that is part of something larger. It links to `href`. `width` and `height` are the picture's proportions in pixels; the stylesheet decides how big it is (`.theme-mark img`). `home` is a word for this site beside the mark, linked to your home page. Without it, the site's name stands there. A logo you set yourself under *Make it yours* replaces the mark.

## `theme.css`

It is loaded after `public/assets/site.css`, which lays out everything through custom properties. Start from one of the files in `themes/`: they show which properties there are.

- Set `--bg` to a colour such as `#102030`. Set it a second time inside `@media (prefers-color-scheme: dark)` for a dark look. Edict reads the two to keep an accent colour of your choice readable. If the header has a background of its own, do the same with `--header-bg`.
- `url()` can name only fonts in the package, such as `url('fonts/harbour.woff2')`. `@import` and other ways to load something are refused.
- `<body>` has the class `theme-<id>`.

Look at the preview in light and dark, on a phone and with a long article before you use it, and check that all text is readable: Edict can't check contrast for you.

## Good to know

- There is room for five uploaded themes.
- The theme in use can't be removed. Choose another one first.
- Uploading needs PHP's `zip` extension (`apt install php-zip`).
- Uploaded themes are in the database, so a database backup has them. The JSON export doesn't: keep your package.
