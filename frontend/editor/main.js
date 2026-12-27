// The article editor. Text is the one thing that must never get lost, so:
// - every change goes to localStorage at once, and to the server within seconds
// - a failed save keeps retrying and says so on screen
// - an expired session keeps the text and picks up the new token after signing in
// - a save based on an older version is refused rather than overwriting newer text
import './editor.css';

import { Editor } from '@tiptap/core';
import { BubbleMenu } from '@tiptap/extension-bubble-menu';
import { TableKit } from '@tiptap/extension-table';
import { Placeholder } from '@tiptap/extensions';
import { TextSelection } from '@tiptap/pm/state';
import StarterKit from '@tiptap/starter-kit';

import { insertCode, WrittenCode } from './code.js';
import { aboutFile, documentIcon, MediaFile, MediaGallery, MediaImage, MediaPlayer, preview, whenReady } from './media.js';
import { insertQuote, Quote } from './quote.js';
import { SlashCommands } from './slash.js';
import { Uploader } from './uploads.js';

const SAVE_DELAY_MS = 3000;
const RETRY_DELAY_MS = 5000;

const app = document.getElementById('editor-app');
const state = JSON.parse(app.dataset.state);
// Each open editor keeps its own backup, so one tab's save can't remove another's text.
const writer = crypto.randomUUID();
const backupPrefix = `edict-draft-${state.id}-`;
const backupKey = backupPrefix + writer;
const field = (id) => document.getElementById(id);

const fields = {
    title: field('title'),
    slug: field('slug'),
    lang: field('lang'),
    teaser: field('teaser'),
    tags: field('tags'),
    cover: field('cover'),
    coverAlt: field('cover-alt'),
};

const statusLine = field('save-status');
const errorLine = field('editor-errors');

// Only what Edict\Content\Body allows. Adding a block type means changing both.
// Tiptap takes the formatting menu out of the page whenever it hides it, and puts it
// back to show it. It doesn't do so at the start, though, so until the first selection
// the menu would sit in the page where the template has it. Out it goes, as after a hide.
const bubbleMenu = field('bubble-menu');
bubbleMenu.remove();

const editor = new Editor({
    element: field('body'),
    // Tiptap would add its base styles as a <style> element, which the CSP forbids. They're in editor.css.
    injectCSS: false,
    content: state.body,
    extensions: [
        StarterKit.configure({
            heading: { levels: [2, 3, 4] },
            underline: false,
            blockquote: false,
            codeBlock: false,
            link: { openOnClick: false, autolink: true, HTMLAttributes: { rel: 'noopener', target: null } },
        }),
        TableKit.configure({ table: { resizable: false } }),
        Placeholder.configure({ placeholder: "Write, or type '/' for blocks" }),
        WrittenCode,
        Quote,
        BubbleMenu.configure({ element: bubbleMenu }),
        MediaImage,
        MediaGallery,
        MediaPlayer.configure({ csrf: () => state.csrf, refreshCsrf: () => refreshToken() }),
        MediaFile,
        SlashCommands.configure({
            actions: {
                chooseFiles: () => field('file-input').click(),
                openLibrary: () => openLibrary(),
            },
        }),
    ],
    editorProps: {
        // The writing area is a text box to screen readers, and a text box needs a name.
        attributes: { 'aria-label': 'Text', 'aria-multiline': 'true' },
        // Word and Excel put a picture of the text on the clipboard as well. Text wins.
        handlePaste: (_view, event) => !event.clipboardData?.types.includes('text/html')
            && receiveFiles(event.clipboardData?.files, editor.state.selection.to),
        handleDrop: (view, event) => receiveFiles(
            event.dataTransfer?.files,
            view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos ?? editor.state.selection.to,
        ),
    },
    onUpdate: () => bodyUpdated(),
    onSelectionUpdate: () => {
        field('table-tools').hidden = !editor.isActive('table');
    },
});

const draft = () => ({
    title: fields.title.value,
    slug: fields.slug.value,
    lang: fields.lang.value,
    teaser: fields.teaser.value,
    tags: fields.tags ? fields.tags.value : '',
    cover: fields.cover.value,
    coverAlt: fields.coverAlt.value,
    body: editor.getJSON(),
});

/* Saving */

let dirty = false;
let saving = null;
let timer = null;
let stopped = false;

const setStatus = (text) => {
    statusLine.textContent = text;
    // For the dot beside it: done, under way, or something to act on. The words stay the message.
    statusLine.dataset.state = /^(Saved|Up to date)/.test(text) ? 'saved' : (/^(Saving|Unsaved)/.test(text) ? 'busy' : 'problem');
};

const backup = () => {
    try {
        localStorage.setItem(backupKey, JSON.stringify({ version: state.version, savedAt: Date.now(), draft: draft() }));
    } catch {
        // Private windows may refuse. The server save is the real one.
    }
};

const clearBackup = () => {
    try {
        localStorage.removeItem(backupKey);
    } catch {
        // See backup().
    }
};

const schedule = (delay) => {
    clearTimeout(timer);
    timer = setTimeout(save, delay);
};

// TipTap normalises a document as soon as the cursor is placed (a trailing paragraph,
// say). That isn't an edit: only content differing from what was last seen counts.
let lastBody = null;

function bodyUpdated() {
    const body = JSON.stringify(editor.getJSON());
    if (lastBody !== null && body !== lastBody) {
        lastBody = body;
        changed();
    }
}

function changed() {
    dirty = true;
    backup();
    if (!stopped) {
        setStatus('Unsaved changes');
        schedule(SAVE_DELAY_MS);
    }
}

const post = (path, body) => fetch(`/admin/articles/${state.id}/${path}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
    credentials: 'same-origin',
    redirect: 'manual',
    body: JSON.stringify(body),
});

// A session that ended redirects (status 0 here), and a new one has a new token.
const refreshToken = async () => {
    const response = await fetch('/admin/csrf', { credentials: 'same-origin', redirect: 'manual' });
    if (!response.ok) {
        return false;
    }
    state.csrf = (await response.json()).csrf;
    document.querySelectorAll('input[name="_csrf"]').forEach((input) => {
        input.value = state.csrf;
    });

    return true;
};

// Readers see the published version, so whatever differs from it is worth a look.
const showPending = (pending) => {
    [field('changes'), field('pending-note')].forEach((element) => {
        if (element) {
            element.hidden = !pending;
        }
    });
};

async function attemptSave() {
    dirty = false;
    let response;
    try {
        setStatus('Saving…');
        response = await post('autosave', { version: state.version, writer, draft: draft() });
    } catch {
        dirty = true;
        setStatus('Not saved: no connection. Retrying…');
        schedule(RETRY_DELAY_MS);

        return;
    }

    if (response.ok) {
        const saved = await response.json().catch(() => null);
        if (saved === null) {
            dirty = true;
            setStatus('Not saved: the server had a problem. Retrying…');
            schedule(RETRY_DELAY_MS);

            return;
        }
        state.version = saved.version;
        showPending(saved.pending);
        if (dirty) {
            backup(); // Typed during the save: keep the newer text under the new version.
            schedule(SAVE_DELAY_MS);
        } else {
            clearBackup();
            setStatus(`Saved ${new Date().toLocaleTimeString()}`);
        }

        return;
    }

    dirty = true;
    backup();
    const failure = await response.clone().json().catch(() => ({}));
    if (response.status === 409) {
        stopped = true;
        setStatus(`Not saved: ${failure.error ?? 'this changed elsewhere.'} Your text is kept here. Copy it, then reload.`);

        return;
    }
    if (response.status === 400 || response.status === 413 || response.status === 422) {
        // Retrying can't help. The next edit tries again, and the text stays here.
        setStatus(`Not saved: ${failure.error ?? 'the server refused this text.'}`);

        return;
    }
    if (response.status === 403 || response.type === 'opaqueredirect') {
        const signedIn = await refreshToken().catch(() => false);
        setStatus(signedIn
            ? 'Not saved yet. Retrying…'
            : 'Not saved: you are signed out. Sign in again in another tab and keep this one open.');
    } else {
        setStatus('Not saved: the server had a problem. Retrying…');
    }
    schedule(RETRY_DELAY_MS);
}

function save() {
    clearTimeout(timer);
    if (saving === null && dirty && !stopped) {
        saving = attemptSave().finally(() => {
            saving = null;
        });
    }

    return saving ?? Promise.resolve();
}

// Saves until nothing is pending, or reports that it can't.
const flush = async () => {
    await saving;
    if (dirty) {
        await save();
    }

    return !dirty;
};

Object.values(fields).forEach((input) => input?.addEventListener('input', changed));

window.addEventListener('beforeunload', (event) => {
    if (dirty || saving !== null || uploader.active > 0) {
        event.preventDefault();
    }
});

/* Text that never reached the server */

const readBackups = () => {
    const backups = [];
    try {
        for (let i = 0; i < localStorage.length; i += 1) {
            const key = localStorage.key(i);
            if (key.startsWith(backupPrefix) && key !== backupKey) {
                backups.push({ key, ...JSON.parse(localStorage.getItem(key)) });
            }
        }
    } catch {
        return [];
    }

    return backups.sort((a, b) => (b.savedAt ?? 0) - (a.savedAt ?? 0));
};

const plainText = (node) => {
    if (node.type === 'text') {
        return node.text;
    }
    const inner = (node.content ?? []).map(plainText);

    return inner.join(node.type === 'doc' || node.type === 'bulletList' || node.type === 'orderedList' ? '\n\n' : '');
};

const removeBackup = (key) => {
    try {
        localStorage.removeItem(key);
    } catch {
        // See backup().
    }
};

// An offer stays until it is answered: typing on or saving doesn't touch these backups.
let offered = null;

const offerNextBackup = () => {
    [offered = null] = readBackups();
    field('restore-banner').hidden = offered === null;
    if (offered === null) {
        return;
    }

    const stale = offered.version !== state.version;
    field('restore-message').textContent = stale
        ? 'Unsaved text from another tab or an earlier session exists, but this article has changed since. Check it before restoring: it replaces what is here.'
        : 'Unsaved text from another tab or an earlier session exists.';
    field('restore-text').textContent = [offered.draft.title, plainText(offered.draft.body)].filter(Boolean).join('\n\n');
};

field('restore-yes').addEventListener('click', () => {
    Object.entries(fields).forEach(([name, input]) => {
        if (input && typeof offered.draft[name] === 'string') {
            input.value = offered.draft[name];
        }
    });
    editor.commands.setContent(offered.draft.body);
    showCover();
    removeBackup(offered.key);
    changed();
    offerNextBackup();
});

field('restore-no').addEventListener('click', () => {
    removeBackup(offered.key);
    offerNextBackup();
});

offerNextBackup();

/* Images */

const uploader = new Uploader(() => state.csrf, refreshToken, field('upload-tray'));

// Where uploads will land, moved along as the text changes during a long upload.
const landingSpots = new Set();
editor.on('transaction', ({ transaction }) => {
    landingSpots.forEach((spot) => {
        spot.position = transaction.mapping.map(spot.position);
    });
});

const canBeInserted = (media) => ['image', 'audio', 'video', 'file'].includes(media?.kind);

// In the order given. Images next to each other become a gallery, each recording a player.
const blocksFor = (media) => {
    const blocks = [];
    let images = [];
    const endImages = () => {
        if (images.length === 1) {
            blocks.push({ type: 'image', attrs: { mediaId: images[0] } });
        } else if (images.length > 1) {
            blocks.push({ type: 'gallery', attrs: { items: images.map((mediaId) => ({ mediaId, alt: '' })) } });
        }
        images = [];
    };
    media.forEach(({ id, kind }) => {
        if (kind === 'image') {
            images.push(id);
        } else {
            endImages();
            blocks.push({ type: kind === 'file' ? 'file' : 'player', attrs: { mediaId: id } });
        }
    });
    endImages();

    return blocks;
};

const insertMedia = (media, position) => {
    const content = blocksFor(media);
    // Whoever is filling in a title or description while a long upload finishes keeps typing there.
    if (document.activeElement?.matches('input:not([type="file"]), textarea')) {
        editor.commands.insertContentAt(position, content, { updateSelection: false });

        return;
    }
    editor.chain().focus().insertContentAt(position, content).run();
    // Inserting leaves the block selected, and the next key would replace it.
    const below = TextSelection.findFrom(editor.state.doc.resolve(editor.state.selection.to), 1, true);
    if (below) {
        editor.view.dispatch(editor.state.tr.setSelection(below).scrollIntoView());
    }
};

// One image becomes an image block, and several at once become a gallery. One at a
// time, so a whole folder doesn't saturate the line or reserve the disk all at once.
const uploadAll = async (files, spot) => {
    landingSpots.add(spot);
    const uploaded = [];
    for (const file of files) {
        const media = await uploader.upload(file);
        uploaded.push(media);
        if (media !== null && !panel.hidden) {
            addToLibrary(media, { first: true });
        }
    }
    landingSpots.delete(spot);

    const usable = uploaded.filter(canBeInserted);
    if (usable.length > 0) {
        insertMedia(usable, spot.position);
    }
};

function receiveFiles(list, position) {
    const files = [...(list ?? [])];
    if (files.length === 0) {
        return false;
    }
    uploadAll(files, { position });

    return true;
}

field('file-input').addEventListener('change', (event) => {
    if (pickingCover) {
        uploadForLibrary([...event.target.files]);
    } else {
        receiveFiles(event.target.files, editor.state.selection.to);
    }
    event.target.value = '';
});

// While choosing a cover: the uploads only go into the open library, to be chosen there.
async function uploadForLibrary(files) {
    for (const file of files) {
        const media = await uploader.upload(file);
        if (media !== null && !panel.hidden) {
            addToLibrary(media, { first: true });
        }
    }
}

/* The media library */

const panel = field('media-panel');
const grid = field('media-grid');
const toggle = field('media-toggle');
const insertButton = field('media-insert');
const moreButton = field('media-more');
let libraryPage = 1;
let chosen = [];
// The library also picks the cover: one image, which goes into the cover field instead.
let pickingCover = false;

// A music note, so a recording stands out among the photos.
const noteIcon = () => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('tile-icon');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', 'M9 18V5l12-2v13M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm12-2a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z');
    svg.append(path);

    return svg;
};

// A turning arc while the server works on a file.
const spinnerIcon = () => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('tile-icon', 'tile-spinner');
    const track = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
    const arc = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
    for (const circle of [track, arc]) {
        circle.setAttribute('cx', '12');
        circle.setAttribute('cy', '12');
        circle.setAttribute('r', '9');
    }
    track.classList.add('spinner-track');
    arc.classList.add('spinner-arc');
    svg.append(track, arc);

    return svg;
};

// Placed where the newest belong, unless the library already shows it.
const placeTile = (tile, first) => {
    if (first) {
        grid.prepend(tile);
    } else {
        grid.append(tile);
    }
};

// Still being processed: shown so it isn't missing, and swapped for the real tile once ready.
const waitingTile = (media, first) => {
    const tile = document.createElement('button');
    tile.type = 'button';
    tile.disabled = true;
    tile.dataset.waitingId = media.id;
    tile.title = media.name;
    tile.classList.add('is-processing');
    const status = document.createElement('span');
    const name = document.createElement('span');
    name.className = 'tile-name';
    name.textContent = media.name;
    tile.append(spinnerIcon(), status, name);
    placeTile(tile, first);
    whenReady(media.id, status, media.kind, 'Processing…', () => !tile.isConnected, (ready) => {
        const before = tile.nextSibling;
        tile.remove();
        addToLibrary(ready, { first, before });
    });
};

const addToLibrary = (media, { first = false, before = undefined } = {}) => {
    if (!canBeInserted(media) || (pickingCover && media.kind !== 'image') || grid.querySelector(`[data-media-id="${media.id}"], [data-waiting-id="${media.id}"]`) !== null) {
        return;
    }
    if (media.status === 'processing') {
        waitingTile(media, first);

        return;
    }
    const url = preview(media);
    if (media.status !== 'ready' || (url === null && !['audio', 'file'].includes(media.kind))) {
        return;
    }
    const button = document.createElement('button');
    button.type = 'button';
    button.dataset.mediaId = media.id;
    button.title = media.name;
    button.setAttribute('aria-pressed', 'false');
    if (url === null) {
        button.classList.add(media.kind === 'file' ? 'is-file' : 'is-audio');
        const name = document.createElement('span');
        name.className = 'tile-name';
        name.textContent = media.name;
        button.append(media.kind === 'file' ? documentIcon() : noteIcon(), name);
        if (media.kind === 'file') {
            button.title = `${media.name} (${aboutFile(media)})`;
        }
    } else {
        const image = document.createElement('img');
        image.src = url;
        image.alt = media.name;
        image.loading = 'lazy';
        button.append(image);
    }
    if (media.kind === 'video') {
        button.classList.add('is-video');
    }
    if (media.animated) {
        button.classList.add('is-animated');
    }
    button.addEventListener('click', () => {
        const selected = chosen.includes(media);
        if (pickingCover && !selected) {
            grid.querySelectorAll('[aria-pressed="true"]').forEach((other) => other.setAttribute('aria-pressed', 'false'));
            chosen = [];
        }
        chosen = selected ? chosen.filter((other) => other !== media) : [...chosen, media];
        button.setAttribute('aria-pressed', String(!selected));
        insertButton.disabled = chosen.length === 0;
    });
    if (before !== undefined) {
        grid.insertBefore(button, before);
    } else {
        placeTile(button, first);
    }
};

const loadLibrary = async () => {
    const response = await fetch(`/admin/media?page=${libraryPage}`, { credentials: 'same-origin', redirect: 'manual' });
    if (!response.ok) {
        setStatus('The media library could not be loaded.');

        return;
    }
    const { media } = await response.json();
    media.forEach((item) => addToLibrary(item));
    moreButton.hidden = media.length === 0;
    libraryPage += 1;
};

function openLibrary(forCover = false) {
    pickingCover = forCover;
    insertButton.textContent = forCover ? 'Use as cover' : 'Insert';
    panel.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    grid.replaceChildren();
    chosen = [];
    insertButton.disabled = true;
    libraryPage = 1;
    loadLibrary();
}

function closeLibrary() {
    pickingCover = false;
    insertButton.textContent = 'Insert';
    panel.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    // Ends the waiting tiles' polling, which stops once a tile is gone.
    grid.replaceChildren();
}

// Matches the width at which the panel makes room instead of covering the article.
const sideBySide = window.matchMedia('(min-width: 50rem)');

toggle.addEventListener('click', () => {
    if (panel.hidden) {
        openLibrary();
    } else {
        closeLibrary();
    }
});
moreButton.addEventListener('click', loadLibrary);
field('media-upload').addEventListener('click', () => field('file-input').click());
insertButton.addEventListener('click', () => {
    if (pickingCover) {
        if (chosen.length > 0) {
            setCover(chosen[0]);
        }
        closeLibrary();
        field('cover-alt').focus();

        return;
    }
    if (chosen.length > 0) {
        insertMedia(chosen, editor.state.selection.to);
    }
    grid.querySelectorAll('[aria-pressed="true"]').forEach((button) => button.setAttribute('aria-pressed', 'false'));
    chosen = [];
    insertButton.disabled = true;
    // On a narrow screen the panel covers the article, so it gets out of the way to show what went in.
    if (!sideBySide.matches) {
        closeLibrary();
    }
});

/* The cover image */

const coverPreview = field('cover-preview');

const showCoverMedia = (media) => {
    const url = media === null ? null : preview(media);
    coverPreview.src = url ?? '';
    coverPreview.hidden = url === null;
    field('cover-remove').hidden = fields.cover.value === '';
    field('cover-alt-field').hidden = fields.cover.value === '';
    field('cover-choose').textContent = fields.cover.value === '' ? 'Choose a cover image…' : 'Choose another…';
};

const coverMissing = field('cover-missing');

function showCover() {
    const id = fields.cover.value;
    showCoverMedia(null);
    coverMissing.hidden = true;
    if (id === '') {
        return;
    }
    fetch(`/admin/media/${id}`, { credentials: 'same-origin', redirect: 'manual' })
        .then((response) => {
            // Deleted from the Media page, and brought back here by restoring an old version.
            if (response.status === 404 && fields.cover.value === id) {
                coverMissing.hidden = false;
            }

            return response.ok ? response.json() : null;
        })
        .then((media) => {
            if (fields.cover.value === id) {
                showCoverMedia(media);
            }
        })
        .catch(() => {});
}

function setCover(media) {
    fields.cover.value = media === null ? '' : String(media.id);
    coverMissing.hidden = true;
    showCoverMedia(media);
    changed();
}

field('cover-choose').addEventListener('click', () => openLibrary(true));
field('cover-remove').addEventListener('click', () => {
    setCover(null);
    field('cover-choose').focus();
});
showCover();

/* Toolbar */

const commands = {
    bold: () => editor.chain().focus().toggleBold().run(),
    italic: () => editor.chain().focus().toggleItalic().run(),
    strike: () => editor.chain().focus().toggleStrike().run(),
    code: () => editor.chain().focus().toggleCode().run(),
    codeBlock: () => insertCode(editor),
    h2: () => editor.chain().focus().toggleHeading({ level: 2 }).run(),
    h3: () => editor.chain().focus().toggleHeading({ level: 3 }).run(),
    quote: () => editor.chain().focus().toggleBlockquote().run(),
    link: () => {
        const entered = window.prompt('Link address (empty removes the link)', editor.getAttributes('link').href ?? '');
        if (entered === null) {
            return;
        }
        const url = entered.trim();
        // The same rules as Edict\\Content\\Body, which would drop anything else on saving.
        if (url !== '' && !/^(https?:\/\/|mailto:|tel:|#|www\.|\/(?!\/))/i.test(url)) {
            setStatus('That link needs to start with https://, www., mailto:, tel:, # or /.');

            return;
        }
        const chain = editor.chain().focus().extendMarkRange('link');
        (url === '' ? chain.unsetLink() : chain.setLink({ href: url })).run();
    },
};

bubbleMenu.addEventListener('click', (event) => {
    const button = event.target.closest('[data-command]');
    if (button) {
        commands[button.dataset.command]();
    }
});

field('code-insert').addEventListener('click', () => insertCode(editor));
field('quote-insert').addEventListener('click', () => insertQuote(editor));

field('table-tools').addEventListener('click', (event) => {
    const button = event.target.closest('[data-table]');
    if (button) {
        editor.chain().focus()[button.dataset.table]().run();
    }
});

/* Preview and publish: both act on the stored draft, so they save first */

field('preview').addEventListener('click', async (event) => {
    event.preventDefault();
    const tab = window.open('about:blank');
    if (!(await flush())) {
        tab?.close();
        setStatus('The preview has to wait until the text is saved.');

        return;
    }
    if (tab) {
        tab.location = event.target.href;
    }
});

// The page compares what is stored. Same tab: going there and back is one thought.
field('changes')?.addEventListener('click', async (event) => {
    event.preventDefault();
    const { href } = event.currentTarget;
    if (await flush()) {
        window.location = href;
    } else {
        setStatus('The comparison has to wait until the text is saved.');
    }
});

/* Share preview: a private link to the current draft. The server keeps only its hash,
   so the link is shown once, right after it is made. */

const shareCreate = field('share-create');
const shareStop = field('share-stop');
const shareLink = field('share-link');
const shareUrl = field('share-url');
const shareStatus = field('share-status');
const shareCopied = field('share-copied');

// One more try with a fresh token if the session's changed (see refreshToken).
const postShare = async (path, body = {}) => {
    let response = await post(path, body);
    if (response.status === 403 || response.type === 'opaqueredirect') {
        if (!(await refreshToken().catch(() => false))) {
            throw new Error('You are signed out. Sign in again in another tab, then try again.');
        }
        response = await post(path, body);
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(data.error ?? 'The server had a problem. Please try again.');
    }

    return data;
};

const shareFailed = (error) => {
    shareStatus.textContent = error instanceof TypeError ? 'No connection. Please try again.' : error.message;
};

shareCreate?.addEventListener('click', async () => {
    shareCreate.disabled = true;
    try {
        const link = await postShare('preview-link');
        shareUrl.value = link.url;
        shareCopied.textContent = '';
        shareLink.hidden = false;
        const until = Object.assign(document.createElement('time'), { dateTime: link.expiresIso, textContent: link.expires });
        shareStatus.replaceChildren('Link made. It works until ', until, ' (Berlin time).');
        shareCreate.textContent = 'New link';
        shareStop.hidden = false;
        shareUrl.focus();
        shareUrl.select();
    } catch (error) {
        shareFailed(error);
    } finally {
        shareCreate.disabled = false;
    }
});

shareStop?.addEventListener('click', async () => {
    shareStop.disabled = true;
    try {
        await postShare('preview-link/stop');
        shareUrl.value = '';
        shareLink.hidden = true;
        shareStatus.textContent = 'Sharing stopped. The link no longer works.';
        shareCreate.textContent = 'Share preview';
        shareStop.hidden = true;
        shareCreate.focus();
    } catch (error) {
        shareFailed(error);
    } finally {
        shareStop.disabled = false;
    }
});

field('share-copy')?.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(shareUrl.value);
        shareCopied.textContent = 'Copied.';

        return;
    } catch {
        // No clipboard API (no HTTPS, say) or no permission: the old way below.
    }
    shareUrl.focus();
    shareUrl.select();
    let copied = false;
    try {
        copied = document.execCommand('copy');
    } catch {
        copied = false;
    }
    shareCopied.textContent = copied ? 'Copied.' : 'Selected: press Ctrl+C (or ⌘C) to copy it.';
});

/* The same piece in the other language. No part of the draft: it is stored as soon as it is chosen. */

const translation = field('translation');
const translationStatus = field('translation-status');
if (translation) {
    const options = [...translation.options];
    let stored = translation.value;

    // Only what is in the other language than the one chosen here, and whatever is set now.
    const offer = () => {
        const chosenNow = translation.value;
        translation.replaceChildren(...options.filter((item) => item.value === '' || item.value === stored || item.dataset.lang !== fields.lang.value));
        translation.value = chosenNow;
        const paired = options.find((item) => item.value === stored && item.value !== '');
        translationStatus.textContent = paired?.dataset.lang === fields.lang.value ? 'Both are in the same language now, so readers see no link.' : '';
    };
    fields.lang.addEventListener('input', offer);
    offer();

    translation.addEventListener('change', async () => {
        translation.disabled = true;
        try {
            // The server compares the languages, so it has to know the one chosen here.
            if (!(await flush())) {
                throw new Error('This has to wait until the text is saved.');
            }
            await postShare('translation', { translation: translation.value === '' ? null : Number(translation.value) });
            stored = translation.value;
            offer();
            translationStatus.textContent = stored === '' ? 'Saved. It has no translation now.' : 'Saved.';
        } catch (error) {
            translation.value = stored;
            translationStatus.textContent = error instanceof TypeError ? 'Not saved: no connection. Please try again.' : `Not saved: ${error.message}`;
        } finally {
            translation.disabled = false;
            translation.focus();
        }
    });
}

const showErrors = (messages) => {
    errorLine.textContent = messages.join(' ');
    errorLine.hidden = messages.length === 0;
    if (messages.length > 0 && fields.slug) {
        document.querySelector('.editor-details').open = true;
    }
};

// at: a datetime-local value in the site's time to schedule for, or '' for now. The server checks it.
const publish = async (at) => {
    showErrors([]);
    if (!(await flush())) {
        showErrors([`${at ? 'Scheduling' : 'Publishing'} has to wait until the text is saved.`]);

        return;
    }

    let response;
    try {
        response = await post('publish', at ? { version: state.version, at } : { version: state.version });
    } catch {
        showErrors([`No connection. Nothing was ${at ? 'scheduled' : 'published'}.`]);

        return;
    }

    const data = await response.json().catch(() => ({}));
    if (response.ok) {
        window.location.assign(data.redirect);
    } else if (data.errors) {
        showErrors(Object.values(data.errors));
        if (data.errors.at) {
            showSchedule(true);
        }
    } else {
        showErrors([data.error ?? 'Nothing was published. Please reload the page and try again.']);
    }
};

/* Scheduling: a time in the field turns Publish into Schedule */

const publishButton = field('publish');
const publishAt = field('publish-at');
const schedulePanel = field('schedule-panel');
const scheduleToggles = [field('schedule-toggle'), field('schedule-change')].filter(Boolean);

const showPublishLabel = () => {
    if (publishButton) {
        publishButton.textContent = publishAt?.value ? 'Schedule' : publishButton.dataset.nowLabel;
    }
};

const showSchedule = (open) => {
    if (!schedulePanel) {
        return;
    }
    schedulePanel.hidden = !open;
    scheduleToggles.forEach((toggle) => toggle.setAttribute('aria-expanded', String(open)));
    if (open) {
        publishAt.focus();
    }
};

scheduleToggles.forEach((toggle) => toggle.addEventListener('click', () => showSchedule(schedulePanel.hidden)));
publishAt?.addEventListener('input', showPublishLabel);
field('publish-at-clear')?.addEventListener('click', () => {
    publishAt.value = '';
    showPublishLabel();
    publishAt.focus();
});
// A reload can keep what was typed in the field: the button has to say what it will do.
showPublishLabel();

publishButton?.addEventListener('click', () => publish(publishAt?.value ?? ''));
field('publish-now')?.addEventListener('click', () => publish(''));

editor.commands.focus('end');
lastBody = JSON.stringify(editor.getJSON());

/* Words, reading time, tag suggestions */

const countLine = field('word-count');
const showCount = () => {
    const words = editor.getText().trim().split(/\s+/).filter(Boolean).length;
    // As readers will see it (migration 0018): 220 words a minute, rounded up.
    const minutes = Math.max(1, Math.ceil(words / 220));
    countLine.textContent = words === 0 ? '' : `${words.toLocaleString()} ${words === 1 ? 'word' : 'words'} · ${minutes} min read`;
};
editor.on('update', showCount);
showCount();

// The tags field holds several, separated by commas: suggest for the one being typed.
const suggestions = field('tag-suggestions');
if (fields.tags && suggestions) {
    const suggest = () => {
        const value = fields.tags.value;
        const cut = value.lastIndexOf(',') + 1;
        const before = value.slice(0, cut);
        const typed = value.slice(cut).trim().toLowerCase();
        const used = new Set(before.split(',').map((tag) => tag.trim().toLowerCase()));
        const lead = before === '' ? '' : `${before.trimEnd()} `;
        suggestions.replaceChildren(...(state.tags ?? [])
            .filter((tag) => !used.has(tag.toLowerCase()) && tag.toLowerCase().startsWith(typed))
            .slice(0, 20)
            .map((tag) => Object.assign(document.createElement('option'), { value: lead + tag })));
    };
    fields.tags.addEventListener('input', suggest);
    fields.tags.addEventListener('focus', suggest);
}
