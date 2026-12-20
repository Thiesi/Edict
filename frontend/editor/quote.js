// Quotes: the box readers see, with a field below it for who said it or where it is from.
// Must match the allow-list in Edict\Content\Body.
import Blockquote from '@tiptap/extension-blockquote';

import { attributeSetter, textField } from './media.js';

export const Quote = Blockquote.extend({
    addAttributes() {
        return {
            source: {
                default: '',
                parseHTML: (element) => element.dataset.source ?? '',
                renderHTML: ({ source }) => (source ? { 'data-source': source } : {}),
            },
        };
    },

    addNodeView() {
        return ({ node, getPos, editor }) => {
            let current = node;
            const updateAttributes = attributeSetter(editor, getPos, () => current);
            const dom = document.createElement('div');
            dom.className = 'editor-quote';
            const contentDOM = document.createElement('blockquote');
            const source = textField('Source (optional)', node.attrs.source, (value) => updateAttributes({ source: value }));
            source.contentEditable = 'false';
            const input = source.querySelector('input');
            input.placeholder = 'Who said it, or where it is from';
            dom.append(contentDOM, source);

            return {
                dom,
                contentDOM,
                update: (updated) => {
                    if (updated.type !== node.type) {
                        return false;
                    }
                    current = updated;
                    // Setting it while typing would move the cursor to the end.
                    if (input.value !== updated.attrs.source) {
                        input.value = updated.attrs.source;
                    }

                    return true;
                },
                stopEvent: (event) => source.contains(event.target) && !['dragover', 'drop'].includes(event.type),
                ignoreMutation: (mutation) => mutation.type !== 'selection' && !contentDOM.contains(mutation.target),
            };
        };
    },
});

// Selected text becomes a quote, as does an empty line. Otherwise a new, empty quote goes
// below the text the cursor is in. In a quote already, the cursor just stays there.
export const insertQuote = (editor) => {
    const { selection } = editor.state;
    const { $from } = selection;
    if (!editor.isActive('blockquote')) {
        const inText = $from.parent.isTextblock;
        if (inText && (!selection.empty || $from.parent.content.size === 0)) {
            editor.commands.setBlockquote();
        } else {
            const at = inText ? $from.after() : selection.to;
            editor.chain()
                .insertContentAt(at, { type: 'blockquote', content: [{ type: 'paragraph' }] })
                .setTextSelection(at + 2)
                .run();
        }
    }
    // At once, unlike the focus command, so the first letters typed land in the quote.
    editor.view.focus();
};
