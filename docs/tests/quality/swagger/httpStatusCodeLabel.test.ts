import { readFileSync } from 'fs'
import { join } from 'path'
import { describe, expect, it } from 'vitest'

import { HTTP_STATUS_CODE, getHttpStatusCodeLabel, type HttpStatusCode } from '../../../src/type/HttpStatusCode.ts'

const SWAGGER = join(import.meta.dirname, '../../../src/data/swagger.json')

type Spec = { paths: Record<string, Record<string, { responses?: Record<string, unknown> }>> }

const spec = JSON.parse(readFileSync(SWAGGER, 'utf-8')) as Spec

// the response cards print `<code> · <label>`, a code without a label would show `undefined`
const usedCodes = [
    ...new Set(
        Object.values(spec.paths).flatMap(path =>
            Object.values(path).flatMap(operation => Object.keys(operation.responses ?? {})),
        ),
    ),
]
    .filter(code => /^\d{3}$/.test(code))
    .map(Number)
    .sort((a, b) => a - b)

describe('HTTP status code labels', () => {
    it('swagger.json documents at least one response', () => {
        expect(usedCodes.length).toBeGreaterThan(0)
    })

    it.each(usedCodes)('status code %i has a label', code => {
        expect(HTTP_STATUS_CODE, `add ${code} to HTTP_STATUS_CODE in src/type/HttpStatusCode.ts`).toHaveProperty(String(code))
        expect(getHttpStatusCodeLabel(code as HttpStatusCode)).not.toBe('')
    })
})
