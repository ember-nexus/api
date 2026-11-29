// Guards the markdown render target against size regressions: a `.md` page is meant for LLM
// consumption, so one that balloons (e.g. POST /search once dumped its full, untruncated
// response schemas and bodies again and again - 50-90 KB) wastes an agent's context window.
import { describe, expect, it } from 'vitest';

import * as endpointRoute from '../../../src/pages/api/[endpoint].md';

const KB = 1024;

// Generous ceiling for any endpoint page; the largest real one is well below it.
const MAX_ENDPOINT_PAGE_KB = 35;
// Explicit budget for the page that regressed (about 36 KB today; the regression was 51 KB).
const MAX_SEARCH_PAGE_KB = 40;

const endpointPaths = await endpointRoute.getStaticPaths();

async function render(props: unknown): Promise<string> {
    const response = await endpointRoute.GET({ props } as never);
    return response.text();
}

describe('markdown endpoint pages stay small', () => {
    it.each(endpointPaths)('endpoint $params.endpoint is under the size limit', async ({ params, props }) => {
        const bytes = Buffer.byteLength(await render(props), 'utf8');
        const limit = params.endpoint === 'post-search' ? MAX_SEARCH_PAGE_KB : MAX_ENDPOINT_PAGE_KB;
        expect(bytes / KB, `${params.endpoint} is ${(bytes / KB).toFixed(1)} KB`).toBeLessThan(limit);
    });
});
