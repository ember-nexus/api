import { describe, it, expect } from 'vitest'
import { readFileSync } from 'fs'
import { join } from 'path'

const SWAGGER_FILE = join(import.meta.dirname, '../../../src/data/swagger.json')

/**
 * Client errors (4xx) mean the same everywhere, e.g. `400`: the request is not valid. One example per status code is
 * enough to show the problem format; more examples bloat the endpoint pages without telling the reader anything new.
 *
 * Exceptions have to be listed explicitly, as `<operationId> <status code>`, e.g. `post-search 400`, together with a
 * comment why the additional examples are relevant.
 */
const ALLOWED_MULTIPLE_EXAMPLES: string[] = []

type MediaType = { example?: unknown; examples?: Record<string, unknown> }
type Operation = { operationId?: string; responses?: Record<string, { content?: Record<string, MediaType> }> }

function findViolations(): string[] {
    const swagger = JSON.parse(readFileSync(SWAGGER_FILE, 'utf8')) as {
        paths: Record<string, Record<string, Operation>>
    }
    const violations: string[] = []
    for (const [path, methods] of Object.entries(swagger.paths)) {
        for (const [method, operation] of Object.entries(methods)) {
            for (const [code, response] of Object.entries(operation.responses ?? {})) {
                if (!code.startsWith('4')) continue
                let count = 0
                for (const media of Object.values(response.content ?? {})) {
                    count += Object.keys(media.examples ?? {}).length + ('example' in media ? 1 : 0)
                }
                const key = `${operation.operationId ?? `${method} ${path}`} ${code}`
                if (count > 1 && !ALLOWED_MULTIPLE_EXAMPLES.includes(key)) {
                    violations.push(`${key}: ${count} examples`)
                }
            }
        }
    }
    return violations
}

describe('swagger error examples', () => {
    it('documents at most one example per endpoint and 4xx status code', () => {
        expect(findViolations()).toEqual([])
    })
})
