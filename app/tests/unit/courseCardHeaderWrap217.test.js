/**
 * Outside test finding 217: two badges on a notice's card left the title a strip of two to four
 * letters. The header wraps now, and the title is not broken inside a word while there is room.
 */
import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const source = readFileSync(resolve(__dirname, '../../src/components/CourseList.vue'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
const rule = (selector) => source.match(new RegExp(`\\n\\${selector} \\{([^}]*)\\}`))[1]

describe('course card header', () => {
	it('wraps the badges below the title', () => {
		expect(rule('.course-card-header')).toMatch(/flex-wrap:\s*wrap/)
		expect(rule('.course-title')).toMatch(/flex:\s*1 1 8em/)
	})

	it('does not allow a break after any letter of the title', () => {
		expect(rule('.course-title')).not.toMatch(/word-break|overflow-wrap:\s*anywhere|min-width:\s*0/)
		expect(rule('.course-title')).toMatch(/overflow-wrap:\s*break-word/)
	})
})
