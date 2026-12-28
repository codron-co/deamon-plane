#!/usr/bin/env node
/*
 * Copies the shared admin UI layer (design tokens, shell, components, shell script) from a
 * Deamon CMS checkout into Plane, so both panels draw from one source.
 *
 *   node tools/sync-deamon-ui.mjs <path-to-deamon-checkout>            write the files
 *   node tools/sync-deamon-ui.mjs <path-to-deamon-checkout> --check    only compare (exit 1 when they differ)
 *
 * Never edit public/css/deamon/* or public/js/deamon/* by hand: change the CMS, then run this.
 * Plane-only rules live in public/css/plane-admin.css (last) and ops*.css. See docs/ui/deamon-admin-ui.md.
 */
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [source, flag] = process.argv.slice(2);
if (!source || !existsSync(join(source, 'resources/css/admin/ui/tokens.css'))) {
    console.error('Usage: node tools/sync-deamon-ui.mjs <path-to-deamon-checkout> [--check]');
    process.exit(2);
}

const plane = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const check = flag === '--check';
const commit = execFileSync('git', ['-C', source, 'log', '-1', '--format=%h', '--', 'resources/css/admin/ui', 'public/js/admin/ui-shell.js'], { encoding: 'utf8' }).trim();
const banner = (from) => `/* Synced from codron-co/deamon ${from} @ ${commit} by tools/sync-deamon-ui.mjs. Do not edit here. */\n`;

// The CMS draws icons with <iconify-icon>; Plane inlines the same Lucide icons as <svg> (x-ops.icon).
const css = (text) => text.replace(/(?<![\w-])iconify-icon(?![\w-])/g, ':is(iconify-icon, svg)');
const js = (text) => text.replaceAll("querySelector('iconify-icon')", "querySelector('iconify-icon, svg')");

const files = [
    ...['tokens', 'base', 'shell', 'components', 'pages'].map((name) => [`resources/css/admin/ui/${name}.css`, `public/css/deamon/${name}.css`, css]),
    ['resources/css/admin/ui/modules/system/auth.css', 'public/css/deamon/auth.css', css],
    ['public/js/admin/ui-shell.js', 'public/js/deamon/ui-shell.js', js],
];

const body = (text) => text.replace(/^\/\* Synced from .*\n/, '');
let stale = 0;
for (const [from, to, transform] of files) {
    const next = transform(readFileSync(join(source, from), 'utf8'));
    const target = join(plane, to);
    if (existsSync(target) && body(readFileSync(target, 'utf8')) === next) {
        continue;
    }
    stale += 1;
    console.log(`${check ? 'differs' : 'updated'}: ${to}`);
    if (!check) {
        writeFileSync(target, banner(from) + next);
    }
}
console.log(stale === 0 ? 'Up to date.' : `${stale} file(s) ${check ? 'differ' : 'written'}.`);
process.exit(check && stale > 0 ? 1 : 0);
