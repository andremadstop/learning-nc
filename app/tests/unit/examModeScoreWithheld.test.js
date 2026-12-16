/**
 * While a graded exam runs on one of its pools, the server keeps the score of a practice attempt
 * to itself: score_percentage, correct_answers and passed come back as null. The result screen
 * must then say so instead of showing "null%" or a "Not passed" the server never decided. A real
 * score of 0 is still shown as 0%.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
})

const store = vi.hoisted(() => ({ trigger: vi.fn(), setExamMode: vi.fn(), updateContext: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn(() => Promise.resolve({ data: {} })), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../../src/confetti.js', () => ({ celebratePerfectSession: vi.fn() }))
vi.mock('../../src/countUp.js', () => ({ countUp: vi.fn() }))
vi.mock('../../src/stores/virtuProfStore.js', () => ({ useOptionalVirtuProfStore: () => store }))

const { stub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, template: '<div />' } }),
	slotStub: (name, cls) => ({ default: { name, template: `<div class="${cls}"><slot /></div>` } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton', 'nc-button'))
vi.mock('@nextcloud/vue/components/NcProgressBar', () => stub('NcProgressBar'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'nc-note'))
vi.mock('@nextcloud/vue/components/NcModal', () => stub('NcModal'))
vi.mock('../../src/components/Certificate.vue', () => stub('Certificate'))
vi.mock('../../src/components/BadgeUnlock.vue', () => stub('BadgeUnlock'))
vi.mock('../../src/components/PbqRenderer.vue', () => stub('PbqRenderer'))
vi.mock('../../src/components/QuestionLanguageSwitcher.vue', () => stub('QuestionLanguageSwitcher'))
vi.mock('../../src/components/QuestionScenario.vue', () => stub('QuestionScenario'))

import ExamMode from '../../src/components/ExamMode.vue'
import axios from '@nextcloud/axios'
import { countUp } from '../../src/countUp.js'

const WITHHELD = 'The result is not shown while an exam on these questions is running.'

describe('ExamMode — a practice result the server withholds', () => {
	let host, app

	beforeEach(() => {
		vi.clearAllMocks()
	})

	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	async function finishWith(completeData) {
		host = document.createElement('div')
		document.body.appendChild(host)
		const exam = ref(null)
		app = createApp({ render: () => h(ExamMode, { ref: exam, poolId: 3, totalQuestions: 2, practice: true }) })
		app.config.globalProperties.t = globalThis.t
		app.config.warnHandler = () => {}
		app.mount(host)
		await nextTick()
		const vm = exam.value
		vm.session = 11
		vm.questions = [
			{ id: 5, text: 'Q5', question_type: 'single', answers: [{ id: 51, text: 'A' }, { id: 52, text: 'B' }] },
			{ id: 6, text: 'Q6', question_type: 'single', answers: [{ id: 61, text: 'A' }, { id: 62, text: 'B' }] },
		]
		vm.userAnswers[5] = 51
		vm.userAnswers[6] = 61
		axios.post.mockImplementation((url) => Promise.resolve({ data: url.endsWith('/complete') ? completeData : [] }))
		await vm.finishExam()
		await nextTick()
		await nextTick()
		return vm
	}

	it('shows a neutral state instead of "null%" and "Not passed"', async () => {
		const vm = await finishWith({
			exam_kind: 'practice', pass_percent: 70, total_questions: 2,
			correct_answers: null, score_percentage: null, passed: null, xp_earned: null,
			review: [], review_withheld: true,
		})

		expect(vm.screen).toBe('results')
		const text = host.textContent
		expect(text).toContain(WITHHELD)
		expect(text).not.toContain('null')
		expect(text).not.toContain('Not passed')
		expect(text).not.toContain('Passed')
		expect(host.querySelector('.result-banner--failed')).toBeNull()
		expect(host.querySelector('.result-banner--neutral')).not.toBeNull()
		// No empty score: neither "%" nor " / 2" without a number.
		expect(host.querySelector('.result-banner__scaled-score')).toBeNull()
		expect([...host.querySelectorAll('.stat-value')].map((e) => e.textContent.trim())).not.toContain('%')
		expect(text).not.toMatch(/(^|\s)\/ 2/)
		expect(countUp).not.toHaveBeenCalled()
		expect(store.trigger).not.toHaveBeenCalledWith('exam-low-score', expect.anything())
	})

	it('a real score of 0 still shows 0% and "Not passed"', async () => {
		await finishWith({
			exam_kind: 'practice', pass_percent: 70, total_questions: 2,
			correct_answers: 0, score_percentage: 0, passed: false, xp_earned: 20,
			review: [],
		})

		const text = host.textContent
		expect(text).not.toContain(WITHHELD)
		expect(text).toContain('Not passed')
		expect(text).toContain('0 / 2')
		expect(host.querySelector('.result-banner--failed')).not.toBeNull()
		expect(store.trigger).toHaveBeenCalledWith('exam-low-score', expect.anything())
	})
})
