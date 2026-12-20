// The languages that get colours. The editor offers them and the reader's script knows
// them, so both always agree. Each also answers to its usual short names, such as "js".
import hljs from 'highlight.js/lib/core';
import apache from 'highlight.js/lib/languages/apache';
import bash from 'highlight.js/lib/languages/bash';
import c from 'highlight.js/lib/languages/c';
import cpp from 'highlight.js/lib/languages/cpp';
import csharp from 'highlight.js/lib/languages/csharp';
import css from 'highlight.js/lib/languages/css';
import diff from 'highlight.js/lib/languages/diff';
import dockerfile from 'highlight.js/lib/languages/dockerfile';
import go from 'highlight.js/lib/languages/go';
import ini from 'highlight.js/lib/languages/ini';
import java from 'highlight.js/lib/languages/java';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import lua from 'highlight.js/lib/languages/lua';
import makefile from 'highlight.js/lib/languages/makefile';
import markdown from 'highlight.js/lib/languages/markdown';
import nginx from 'highlight.js/lib/languages/nginx';
import perl from 'highlight.js/lib/languages/perl';
import pf from 'highlight.js/lib/languages/pf';
import php from 'highlight.js/lib/languages/php';
import powershell from 'highlight.js/lib/languages/powershell';
import python from 'highlight.js/lib/languages/python';
import ruby from 'highlight.js/lib/languages/ruby';
import rust from 'highlight.js/lib/languages/rust';
import shell from 'highlight.js/lib/languages/shell';
import sql from 'highlight.js/lib/languages/sql';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';

export const GRAMMARS = {
    apache, bash, c, cpp, csharp, css, diff, dockerfile, go, ini, java, javascript, json, lua, makefile,
    markdown, nginx, perl, pf, php, powershell, python, ruby, rust, shell, sql, typescript, xml, yaml,
};

// What people see, sorted by name.
export const NAMES = {
    apache: 'Apache config',
    c: 'C',
    csharp: 'C#',
    cpp: 'C++',
    css: 'CSS',
    diff: 'Diff',
    dockerfile: 'Dockerfile',
    go: 'Go',
    xml: 'HTML, XML',
    ini: 'INI, TOML',
    java: 'Java',
    javascript: 'JavaScript',
    json: 'JSON',
    lua: 'Lua',
    makefile: 'Makefile',
    markdown: 'Markdown',
    nginx: 'nginx config',
    perl: 'Perl',
    pf: 'PF rules',
    php: 'PHP',
    powershell: 'PowerShell',
    python: 'Python',
    ruby: 'Ruby',
    rust: 'Rust',
    bash: 'Shell script',
    sql: 'SQL',
    shell: 'Terminal session',
    typescript: 'TypeScript',
    yaml: 'YAML',
};

Object.entries(GRAMMARS).forEach(([id, grammar]) => hljs.registerLanguage(id, grammar));

// The language a name or short name stands for, or undefined if it gets no colours.
export const idOf = (name) => {
    const grammar = hljs.getLanguage(name ?? '');

    return grammar && Object.keys(GRAMMARS).find((id) => hljs.getLanguage(id) === grammar);
};

export { hljs };
