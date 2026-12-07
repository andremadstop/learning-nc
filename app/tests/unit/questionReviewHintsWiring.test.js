/**
 * S20: the review hints of a course lead sit in the weak-questions sub-tab, above the existing
 * loading/empty/table chain, so they show whatever weakQuestions.length is.
 * (The component tests here are method-level; the template is checked at the source, as in
 * weakQuestionsOverflow96.test.js.)
 */
import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const SOURCE = readFileSync(resolve(__dirname, '../../src/components/CourseTabTeilnehmer.vue'), 'utf8')
const TEMPLATE = SOURCE.slice(0, SOURCE.indexOf('<script'))

describe('QuestionReviewHints in the weak-questions sub-tab', () => {
	it('is registered and sits inside the instructor-only weak-questions block, before the chain', () => {
		expect(SOURCE).toMatch(/import QuestionReviewHints from '\.\/QuestionReviewHints\.vue'/)
		const block = TEMPLATE.indexOf("currentSubTab === 'weak-questions' && isInstructor")
		const hints = TEMPLATE.indexOf('<QuestionReviewHints')
		const chain = TEMPLATE.indexOf('v-if="loadingWeakQuestions"')
		expect(block).toBeGreaterThan(0)
		expect(hints).toBeGreaterThan(block)
		expect(hints).toBeLessThan(chain)
		expect(TEMPLATE.slice(hints, TEMPLATE.indexOf('/>', hints))).toContain(':course-id=')
	})
})
