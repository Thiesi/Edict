// Code blocks in an article: colours, the language's name and a Copy button. Without
// JavaScript, and in the feed, the code is there in plain.
import { hljs, idOf, NAMES } from './languages.js';

// Longer code stays plain, so a huge listing can't hold up the page.
const MAX_LENGTH = 50_000;

const WORDS = {
    de: { copy: 'Kopieren', copied: 'Kopiert', failed: 'Kopieren ging nicht' },
    en: { copy: 'Copy', copied: 'Copied', failed: 'Couldn’t copy' },
};

document.querySelectorAll('article pre > code').forEach((code) => {
    const pre = code.parentElement;
    const words = WORDS[code.closest('[lang]')?.lang] ?? WORDS.en;
    const language = [...code.classList].find((name) => name.startsWith('language-'))?.slice('language-'.length) ?? '';
    const known = idOf(language);
    const text = code.textContent;

    if (known && text.length <= MAX_LENGTH) {
        code.innerHTML = hljs.highlight(text, { language: known, ignoreIllegals: true }).value;
    }

    const bar = document.createElement('div');
    bar.className = 'code-bar';
    const name = document.createElement('span');
    name.className = 'code-language';
    name.textContent = known ? NAMES[known] : language;
    bar.append(name);

    // Browsers offer the clipboard only on secure pages.
    if (navigator.clipboard) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'code-copy';
        button.textContent = words.copy;
        const status = document.createElement('span');
        status.className = 'visually-hidden';
        status.setAttribute('role', 'status');
        let timer;
        button.addEventListener('click', async () => {
            const result = await navigator.clipboard.writeText(text).then(() => words.copied, () => words.failed);
            button.textContent = result;
            status.textContent = result;
            clearTimeout(timer);
            timer = setTimeout(() => {
                button.textContent = words.copy;
                status.textContent = '';
            }, 2000);
        });
        bar.append(button, status);
    }

    if (name.textContent !== '' || bar.childElementCount > 1) {
        const block = document.createElement('div');
        block.className = 'code-block';
        pre.replaceWith(block);
        block.append(bar, pre);
    }
});
