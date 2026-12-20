// Copy buttons: <button data-copy="id of the input" hidden>, followed by an element with
// role="status" that says what happened.
(() => {
    'use strict';

    const copy = async (input) => {
        try {
            await navigator.clipboard.writeText(input.value);

            return true;
        } catch {
            // No clipboard API (no HTTPS, say) or no permission: the old way below.
        }
        input.focus();
        input.select();
        try {
            return document.execCommand('copy');
        } catch {
            return false;
        }
    };

    for (const button of document.querySelectorAll('button[data-copy]')) {
        const input = document.getElementById(button.dataset.copy);
        const status = button.nextElementSibling;
        button.hidden = false;
        button.addEventListener('click', async () => {
            status.textContent = await copy(input) ? 'Copied.' : 'Selected: press Ctrl+C (or ⌘C) to copy it.';
        });
    }
})();
