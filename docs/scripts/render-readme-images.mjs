/**
 * Renders the images of the READMEs into public/readme: builds the pages of readme-images/ with Astro, serves them and
 * takes screenshots with Chromium. Needs a browser, therefore it runs in the Playwright container, see
 * `task docs:readme-images:generate`. The build step runs in the docs container (`--build`).
 *
 * overview.png, log4j-example.png: 880 px wide, at 2x.
 * <label>.webp, <label>-still.webp: animated labels with a shimmer, and a still one for prefers-reduced-motion. Their
 * image is exactly twice the size at which the READMEs show them (the printed width), so that a browser maps one image
 * pixel to one screen pixel on high density screens and exactly two to one on others. They are rendered at twice that
 * size and scaled down, which gives smoother edges than the antialiasing of the browser alone.
 */
import { execFileSync } from 'node:child_process';
import { mkdir } from 'node:fs/promises';
import { createServer } from 'node:http';

const site = './node_modules/.cache/readme-images/site';
const out = './public/readme';

if (process.argv.includes('--build')) {
  execFileSync('node_modules/.bin/astro', ['build', '--config', 'astro.readme-images.config.mjs'], { stdio: 'inherit' });
  process.exit(0);
}

const { chromium } = await import('@playwright/test');
const { default: sirv } = await import('sirv');
// sharp of the docs container is built for Alpine (musl), this container uses glibc
const { default: sharp } = await import(process.env.SHARP_MODULE ?? 'sharp');

/** Height of a label in the READMEs, see UseCaseLabel.astro. */
const LABEL_HEIGHT = 26;
const SUPERSAMPLING = 2;
const SHIMMER_SECONDS = 0.8;
const FPS = 25;

await mkdir(out, { recursive: true });
const server = createServer(sirv(site, { extensions: ['html'] }));
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ args: ['--font-render-hinting=none', '--disable-lcd-antialiasing'] });
const errors = [];

async function open(path, viewport, deviceScaleFactor) {
  const page = await browser.newPage({ viewport, deviceScaleFactor });
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('console', (message) => message.type() === 'error' && errors.push(message.text()));
  await page.goto(`${base}/${path}`, { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  return page;
}

async function renderPictures() {
  for (const name of ['overview', 'log4j-example']) {
    const page = await open(name, { width: 880, height: 900 }, 2);
    await page.waitForTimeout(2500); // the graphs lay themselves out
    await page.locator('#pic').screenshot({ path: `${out}/${name}.png`, omitBackground: true, scale: 'device' });
    console.log(name);
    await page.close();
  }
}

async function renderLabels() {
  const page = await open('labels', { width: 400, height: 200 }, 2 * SUPERSAMPLING);
  const labels = await page.evaluate(() =>
    [...document.querySelectorAll('.use-case-label')].map((label) => {
      // whole pixels, the image is exactly twice as large
      const shown = Math.ceil(label.getBoundingClientRect().width);
      label.style.width = `${shown}px`;
      const { name, period, offset } = label.dataset;
      return { name, shown, period: Number(period), offset: Number(offset) };
    }),
  );

  const frameCount = Math.round(SHIMMER_SECONDS * FPS);
  const frameDuration = 1000 / FPS;
  for (const { name, shown, period, offset } of labels) {
    const label = page.locator(`.use-case-label[data-name="${name}"]`);
    // the CSS animation of the component is paused and moved to the wanted time
    const frame = async (milliseconds) => {
      await label.evaluate((element, time) => {
        for (const animation of element.getAnimations({ subtree: true })) {
          animation.pause();
          animation.currentTime = time;
        }
      }, milliseconds);
      const screenshot = await label.screenshot({ omitBackground: true, scale: 'device' });
      return sharp(screenshot)
        .resize(2 * shown, 2 * LABEL_HEIGHT, { fit: 'fill', kernel: 'lanczos3' })
        .png()
        .toBuffer();
    };

    // before its offset the animation has not started, which shows the label without shimmer
    const frames = [await frame(0)];
    // lossless: lossy WebP halves the color resolution, which blurs red text on a transparent background
    const webp = { lossless: true, exact: true, effort: 6 };
    await sharp(frames[0]).webp(webp).toFile(`${out}/${name}-still.webp`);
    for (let i = 0; i < frameCount; i++) {
      frames.push(await frame(offset * 1000 + (SHIMMER_SECONDS * 1000 * (i + 0.5)) / frameCount));
    }
    frames.push(frames[0]);
    await sharp(frames, { join: { animated: true } })
      .webp({
        ...webp,
        loop: 0,
        delay: [offset * 1000, ...Array(frameCount).fill(frameDuration), (period - offset) * 1000 - frameCount * frameDuration],
      })
      .toFile(`${out}/${name}.webp`);
    console.log(`${name}: width="${shown}", every ${period} s`);
  }
}

try {
  await renderPictures();
  await renderLabels();
  if (errors.length > 0) throw new Error(errors.join('\n'));
} finally {
  await browser.close();
  server.close();
}
