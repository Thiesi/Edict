// Prints the licences of everything the build puts into the browser bundles: the
// dependencies of the editor and the code blocks, and the themes' fonts. They ask for
// their text to go with every copy. Usage: node scripts/licences.js >THIRD-PARTY.txt
import { existsSync, readdirSync, readFileSync } from 'node:fs';

const { packages } = JSON.parse(readFileSync('package-lock.json', 'utf8'));
const shipped = Object.entries(packages).filter(([path, info]) => path !== '' && (!info.dev || path.startsWith('node_modules/@fontsource/')) && existsSync(path));

const parts = ['Third-party software and fonts in Edict’s browser files.\nThe PHP packages keep their licences in their own folders in vendor/.'];
for (const [path, info] of shipped) {
    const file = readdirSync(path).find((name) => /^(licen[cs]e|copying)(\.|$)/i.test(name));
    if (file === undefined && info.license === undefined) {
        throw new Error(`${path} names no licence`);
    }
    const name = path.slice(path.lastIndexOf('node_modules/') + 'node_modules/'.length);
    parts.push(`${name} ${info.version} (${info.license ?? 'see below'})\n\n${file === undefined ? 'The package has no licence file of its own.' : readFileSync(`${path}/${file}`, 'utf8').trim()}`);
}
if (parts.length < 20) {
    throw new Error('Run npm ci first: most packages are missing.');
}

console.log(parts.join(`\n\n${'='.repeat(80)}\n\n`));
