// @ts-check
import { defineConfig } from 'astro/config';
import { copyFileSync, mkdirSync } from 'fs';
import { resolve } from 'path';

import tailwindcss from '@tailwindcss/vite';

/**
 * Vite plugin: copies src/data/swagger.json → public/swagger.json so the
 * file is served as a static asset and survives the production build.
 */
function copySwaggerPlugin() {
  return {
    name: 'copy-swagger',
    buildStart() {
      const src  = resolve('./src/data/swagger.json');
      const dest = resolve('./public/swagger.json');
      try {
        mkdirSync(resolve('./public'), { recursive: true });
        copyFileSync(src, dest);
      } catch (e) {
        console.warn('[copy-swagger] Could not copy swagger.json:', e.message);
      }
    },
  };
}

import mdx from '@astrojs/mdx';
import sitemap from '@astrojs/sitemap';

import alpinejs from '@astrojs/alpinejs';

import expressiveCode from 'astro-expressive-code';

import icon from 'astro-icon';
import {footnoteBackrefAugmentation, httpMethodAugmentation, inlineCodeAttrs, linkAugmentation, statusHints} from "./src/plugins/rehype";
import mdRobotsHeaders from "./src/plugins/mdRobotsHeaders.ts";
import pagefind from "./src/plugins/pagefind.ts";
import trailingSlashRedirect from "./src/plugins/trailingSlashRedirect.ts";
import { buildLastmodMap, schemaLastmod } from "./src/lib/lastmod.ts";

import { prettyJson } from "./src/plugins/remark/prettyJson.ts";
import { removedLines } from "./src/plugins/remark/removedLines.ts";
import mdxRollup from '@mdx-js/rollup';
import remarkFrontmatter from 'remark-frontmatter';
import remarkGfm from 'remark-gfm';

/**
 * Second MDX compilation, for the markdown render target (`<route>.md`).
 *
 * @astrojs/mdx's own vite plugin filters on the exact id `/\.mdx$/`, so a
 * query-suffixed id like `foo.mdx?md` never reaches it and is free for this
 * plugin to claim instead — see fact 2 in task.md.
 *
 * @mdx-js/rollup can't be handed `include: /\.mdx\?md$/` directly: its
 * `transform` hook does `id.split('?')[0]` *before* running the `include`
 * filter (see node_modules/@mdx-js/rollup/lib/index.js), so the filter only
 * ever sees the query-less path and a query-based include can never match.
 * This thin wrapper gates on the raw id itself and calls the underlying
 * compiler directly, bypassing that filter entirely.
 */
function mdxMarkdownPlugin() {
  const compiler = mdxRollup({
    jsxImportSource: 'mdmx',
    elementAttributeNameCase: 'react',
    remarkPlugins: [remarkFrontmatter, remarkGfm, removedLines, prettyJson],
    // Only inlineCodeAttrs: strips the `{.hl-1}`-style meta blob from the
    // inline code's own text (content, not styling) before the mdmx JSX
    // runtime sees it. No expressive-code, no link/http-method augmentation —
    // those only apply to HTML.
    rehypePlugins: [inlineCodeAttrs],
  });
  const isMdMdx = (id) => id.endsWith('.mdx?md');

  return {
    name: 'mdx-markdown-target',
    enforce: 'pre',
    async resolveId(source, importer, options) {
      if (!isMdMdx(source)) return null;
      // Force the query to survive resolution: resolve the bare path, then
      // re-attach `?md` to whatever id Vite's default resolver produced.
      const resolved = await this.resolve(source.slice(0, -3), importer, {
        ...options,
        skipSelf: true,
      });
      if (!resolved) return null;
      return `${resolved.id.split('?')[0]}?md`;
    },
    async transform(code, id) {
      if (!isMdMdx(id)) return null;
      return compiler.transform.call(this, code, id.slice(0, -3));
    },
  };
}

const lastmods = buildLastmodMap();
const schemaDate = schemaLastmod();

/**
 * Sitemap entries use the same slash-free canonical URLs as `<link rel="canonical">` (the
 * server 301-redirects `/foo/` to `/foo`), plus `<lastmod>` from the page's source file.
 */
function serializeSitemapItem(item) {
  const url = new URL(item.url);
  if (url.pathname !== '/') url.pathname = url.pathname.replace(/\/$/, '');
  item.url = url.href;
  const date = url.pathname.startsWith('/openapi-schema/') ? schemaDate : lastmods.get(url.pathname);
  if (date) item.lastmod = date;
  return item;
}

export default defineConfig({
  vite: {
    plugins: [tailwindcss(), copySwaggerPlugin(), mdxMarkdownPlugin()],
    resolve: {
      alias: {
        'mdmx/jsx-runtime': resolve('./src/mdmx/jsx-runtime.ts'),
        'mdmx/jsx-dev-runtime': resolve('./src/mdmx/jsx-runtime.ts'),
      },
    },
    build: {
      rollupOptions: {
        output: {
          // Split the heavy Lit/G6/Vaadin dependency tree into a dedicated
          // vendor chunk.  This chunk is only fetched on pages that actually
          // render <g6-graph> or <json-table> (via the lazy-loader in
          // Default.astro), and is cached across navigations separately from
          // the small per-page JS that every page needs.
          manualChunks(id) {
            if (
              id.includes('/node_modules/@antv/') ||
              id.includes('/node_modules/lit') ||
              id.includes('/node_modules/@lit/') ||
              id.includes('/node_modules/@vaadin/')
            ) {
              return 'vendor-lit-g6';
            }
          },
        },
      },
    },
  },
  build: {
    inlineStylesheets: 'never',
  },
  server: {
    host: true,
    // 'docs' is the docker-compose service name — the `e2e` (Playwright) container reaches
    // the preview server as http://docs:4322, so it needs to pass Astro/Vite's Host check too.
    allowedHosts: ['localhost', 'docs']
  },
  site: 'https://api.docs.ember-nexus.dev',
  // pages which moved, so that links to their old URLs keep working
  redirects: {
    '/guide/migrating-to-0-2-0': '/guide/migration/migrating-to-0-2-0',
    '/reference/databases/neo4j': '/reference/databases/graph-databases',
    '/reference/databases/mongodb': '/reference/databases/document-databases',
    '/reference/databases/elasticsearch': '/reference/databases/search-engines',
  },
  integrations: [
    trailingSlashRedirect(),
    mdRobotsHeaders(),
    expressiveCode(),
    mdx(),
    sitemap({ serialize: serializeSitemapItem }),
    alpinejs(),
    icon(),
    pagefind(),
    // The compression takes about as long as rendering the pages (hundreds of images) and needs a lot of memory; it only
    // changes the size of the files. Builds which only test the site (CI) set DOCS_FAST_BUILD=1 and skip it.
    ...(process.env.DOCS_FAST_BUILD === '1' ? [] : [(await import("@playform/compress")).default({
      CSS: false, // csso + lightningcss break Tailwind's responsive utilities (sm: prefixes)
      // the images of the READMEs are encoded lossless and animated already, see scripts/render-readme-images.mjs
      Exclude: [(file) => file.includes('/readme/')],
    })]),
  ],
  markdown: {
    remarkPlugins: [prettyJson],
    shikiConfig: {
      theme: 'min-light',
      langs: [
        "json",
        "text"
      ]
    },
    // These are picked up by both pipelines:
    // - @astrojs/mdx reads config.markdown.rehypePlugins via extendMarkdownConfig:true
    // - Astro's legacy migration moves them into the default processor for .md files
    // astro-expressive-code appends its own rehypeExpressiveCode plugin via the same
    // mechanism, so it always runs after our plugins. The deprecation warning about
    // this legacy field is an upstream issue in astro-expressive-code.
    rehypePlugins: [httpMethodAugmentation, linkAugmentation, inlineCodeAttrs, footnoteBackrefAugmentation, statusHints],
  }
});
