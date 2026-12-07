import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	t: (app, text, vars, n, opts) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => (opts?.escape === false ? String(vars[k]) : String(vars[k]).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'))) : text),
	getLanguage: () => 'en',
	getCanonicalLocale: () => 'en-US',
	isRTL: () => false,
}))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({
	default: { name: 'NcNoteCard', props: ['type'], template: '<div class="note" :data-type="type"><slot /></div>' },
}))
vi.mock('../../src/services/TutorProfileService.js', () => ({ getQuestionHints: vi.fn() }))

import { mount, flush } from './helpers/mountLite.js'
import { getQuestionHints } from '../../src/services/TutorProfileService.js'
import QuestionReviewHints from '../../src/components/QuestionReviewHints.vue'

const hint = (extra = {}) => ({
	question_id: 1, pool_id: 2, question_text: 'Which port?', option_text: '8080', option_share: 62, answers: 40, concepts: [], ...extra,
})

describe('QuestionReviewHints', () => {
	beforeEach(() => getQuestionHints.mockReset())

	it('renders a warning per hint with share, answers and option', async () => {
		getQuestionHints.mockResolvedValue({ hints: [hint({ concepts: ['ports', 'nat'] }), hint({ question_id: 2 })], thresholds: {} })
		const w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(getQuestionHints).toHaveBeenCalledWith(3)
		const notes = w.findAll('.note')
		expect(notes.length).toBe(2)
		expect(notes[0].attributes('data-type')).toBe('warning')
		expect(notes[0].text()).toContain('Check this question: Which port?')
		expect(notes[0].text()).toContain('At least 62% of 40+ answers chose: 8080')
		expect(notes[0].text()).toContain('Frequent misconception: ports, nat')
		expect(notes[1].text()).not.toContain('Frequent misconception')
	})

	it('shows hint texts literally', async () => {
		getQuestionHints.mockResolvedValue({ hints: [hint({ question_text: '<img src=x onerror=alert(1)>' })] })
		const w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(w.find('img').exists()).toBe(false)
		expect(w.text()).toContain('<img src=x onerror=alert(1)>')
	})

	it('does not double-escape & and < in hint texts', async () => {
		getQuestionHints.mockResolvedValue({ hints: [hint({ option_text: 'A & <b>x</b>' })] })
		const w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(w.find('b').exists()).toBe(false)
		expect(w.text()).toContain('A & <b>x</b>')
	})

	it('renders nothing for an empty list, a malformed answer or an error', async () => {
		getQuestionHints.mockResolvedValue({ hints: [] })
		let w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(w.find('.question-review-hints').exists()).toBe(false)
		getQuestionHints.mockResolvedValue({})
		w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(w.find('.question-review-hints').exists()).toBe(false)
		getQuestionHints.mockRejectedValueOnce(Object.assign(new Error('403'), { response: { status: 403 } }))
		w = mount(QuestionReviewHints, { props: { courseId: 3 } })
		await flush()
		expect(w.find('.question-review-hints').exists()).toBe(false)
		expect(w.text()).toBe('')
	})
})
