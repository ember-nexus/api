// @ts-check
// Second Astro entry point: the pages of the images of the READMEs, built into node_modules/.cache and screenshotted by
// scripts/render-readme-images.mjs (`task docs:readme-images:generate`). Not part of the docs site.
import { defineConfig } from 'astro/config';

export default defineConfig({
  srcDir: './readme-images',
  // fonts and logo of the docs
  publicDir: './public',
  outDir: './node_modules/.cache/readme-images/site',
  cacheDir: './node_modules/.cache/readme-images/astro',
  build: { format: 'file', inlineStylesheets: 'never' },
  devToolbar: { enabled: false },
});
