// Code blocks: colours while writing, and a language choice on each block.
import CodeBlockLowlight from '@tiptap/extension-code-block-lowlight';
import { createLowlight } from 'lowlight';

import { GRAMMARS, idOf, NAMES } from '../code/languages.js';

const lowlight = {
    ...createLowlight(GRAMMARS),
    // A block without a language stays plain, as readers see it, instead of being guessed at.
    highlightAuto: () => ({ type: 'root', children: [] }),
};

const option = (value, label) => {
    const element = document.createElement('option');
    element.value = value;
    element.textContent = label;

    return element;
};

export const WrittenCode = CodeBlockLowlight.extend({
    addNodeView() {
        return ({ node, editor, getPos }) => {
            let language = null;
            const dom = document.createElement('div');
            dom.className = 'editor-code';
            const select = document.createElement('select');
            select.contentEditable = 'false';
            select.setAttribute('aria-label', 'Language of this code');
            const pre = document.createElement('pre');
            const contentDOM = document.createElement('code');
            pre.append(contentDOM);
            dom.append(select, pre);

            const show = (current) => {
                language = current.attrs.language || '';
                const known = idOf(language);
                select.replaceChildren(option('', 'No language'), ...Object.entries(NAMES).map(([id, name]) => option(id, name)));
                // One from the API that gets no colours is kept until another is chosen.
                if (language !== '' && !known) {
                    select.append(option(language, `${language} (no colours)`));
                }
                select.value = known ?? language;
            };
            show(node);

            select.addEventListener('change', () => {
                const pos = getPos();
                if (pos !== undefined) {
                    // Not setNodeAttribute: the colours don't follow that step unless the cursor is in the block.
                    editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, undefined, { language: select.value || null }));
                }
            });

            return {
                dom,
                contentDOM,
                update: (updated) => {
                    if (updated.type !== node.type) {
                        return false;
                    }
                    if ((updated.attrs.language || '') !== language) {
                        show(updated);
                    }

                    return true;
                },
                stopEvent: (event) => event.target === select,
                ignoreMutation: (mutation) => mutation.type !== 'selection' && !contentDOM.contains(mutation.target),
            };
        };
    },
}).configure({ lowlight });

// Selected lines become one block. Without a selection, a new block goes below the text
// the cursor is in, or takes the place of an empty line.
export const insertCode = (editor) => {
    const { doc, selection } = editor.state;
    const { $from, $to } = selection;
    if ($from.parent.type.name === 'codeBlock') {
        editor.view.focus();

        return;
    }

    let from = selection.to;
    let to = selection.to;
    let text = '';
    const range = $from.parent.isTextblock ? $from.blockRange($to) : null;
    if (range) {
        const blocks = Array.from({ length: range.endIndex - range.startIndex }, (_, index) => range.parent.child(range.startIndex + index));
        let onlyText = blocks.every((block) => block.isTextblock);
        blocks.forEach((block) => block.forEach((child) => {
            onlyText &&= child.isText || child.type.name === 'hardBreak';
        }));
        const empty = blocks.length === 1 && blocks[0].content.size === 0;
        [from, to] = [range.end, range.end];
        if (onlyText && (empty || !selection.empty)) {
            from = range.start;
            text = doc.textBetween(range.start, range.end, '\n', '\n');
        }
    }
    const { codeBlock } = editor.schema.nodes;
    const node = codeBlock.create(null, text === '' ? null : editor.schema.text(text));
    editor.chain()
        .insertContentAt({ from, to }, node.toJSON())
        .setTextSelection(from + 1 + text.length)
        .run();
    // At once, unlike the focus command, so the first letters typed land in the block.
    editor.view.focus();
};
