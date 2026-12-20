import { defineConfig } from 'vite';

// The script for articles with code blocks. It is separate from the editor's bundle, since
// readers load it, and it runs after that build, which empties public/assets/build.
export default defineConfig({
    publicDir: false,
    build: {
        outDir: 'public/assets/build/reader',
        emptyOutDir: true,
        lib: {
            entry: 'frontend/code/reader.js',
            formats: ['iife'],
            name: 'EdictCode',
            fileName: () => 'code.js',
        },
    },
});
