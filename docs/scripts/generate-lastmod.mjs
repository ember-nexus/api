#!/usr/bin/env node
// Writes `src/data/lastmod.json`: source file (relative to docs/) -> last git commit date (ISO 8601),
// for every content file plus swagger.json. The sitemap (`src/lib/lastmod.ts`) reads it to emit
// `<lastmod>`.
//
// Needed because the production Docker build only gets `docs/` as its build context - there is no
// `.git` inside it. CI runs this script on the host (full history) right before `docker build`;
// local builds with a `.git` available don't need it, `src/lib/lastmod.ts` asks git directly.
import { execFileSync } from 'node:child_process';
import { readdirSync, statSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, relative } from 'node:path';

const root = fileURLToPath(new URL('..', import.meta.url));

function walk(dir) {
    return readdirSync(dir).flatMap((name) => {
        const full = join(dir, name);
        return statSync(full).isDirectory() ? walk(full) : [full];
    });
}

/** Last commit date per file, relative to `root`; files git doesn't know are omitted. */
export function gitDates(files) {
    const result = {};
    for (const file of files) {
        try {
            const out = execFileSync('git', ['log', '-1', '--format=%cI', '--', file], {
                cwd: root,
                encoding: 'utf8',
                stdio: ['ignore', 'pipe', 'ignore'],
            }).trim();
            if (out) result[file] = out;
        } catch {
            // not a git checkout - caller falls back to lastmod.json / no lastmod
        }
    }
    return result;
}

export function contentFiles() {
    return [
        ...['pages', 'endpoints', 'commands'].flatMap((d) => walk(join(root, 'src/data', d))),
        join(root, 'src/data/swagger.json'),
    ]
        .map((f) => relative(root, f))
        .filter((f) => /\.(mdx?|json)$/.test(f));
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const dates = gitDates(contentFiles());
    writeFileSync(join(root, 'src/data/lastmod.json'), JSON.stringify(dates, null, 2) + '\n');
    console.log(`[lastmod] wrote ${Object.keys(dates).length} entries`);
}
