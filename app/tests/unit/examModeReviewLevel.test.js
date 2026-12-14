import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
})

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn(() => Promise.resolve({ data: {} })), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../../src/confetti.js', () => ({ celebratePerfectSession: vi.fn() }))
vi.mock('../../src/countUp.js', () => ({ countUp: vi.fn() }))
vi.mock('../../src/stores/virtuProfStore.js', () => ({ useOptionalVirtuProfStore: () => null }))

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

describe('ExamMode review levels of a graded exam', () => {
	let host, app

	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	async function finishWith(completeData, questions) {
		host = document.createElement('div')
		document.body.appendChild(host)
		const exam = ref(null)
		app = createApp({ render: () => h(ExamMode, { ref: exam, poolId: 3, totalQuestions: questions.length }) })
		app.config.globalProperties.t = globalThis.t
		app.config.warnHandler = () => {}
		app.mount(host)
		await nextTick()
		const vm = exam.value
		vm.session = 11
		vm.questions = questions
		vm.userAnswers[5] = 51
		vm.userAnswers[6] = [61, 62]
		axios.post.mockImplementation((url) => Promise.resolve({ data: url.endsWith('/complete') ? completeData : {} }))
		await vm.finishExam()
		await nextTick()
		return vm
	}

	const questions = [
		{ id: 5, text: 'Single', question_type: 'single', answers: [{ id: 51, text: 'Mine' }, { id: 52, text: 'Other' }] },
		{ id: 6, text: 'Multi', question_type: 'multi', answers: [{ id: 61, text: 'M1' }, { id: 62, text: 'M2' }, { id: 63, text: 'M3' }] },
	]

	it("level 'wrong': shows right/wrong and the own choice, never a correct answer", async () => {
		const vm = await finishWith({
			total_questions: 2, correct_answers: 0, score_percentage: 0, review_level: 'wrong',
			review: [
				{ questionId: 5, questionText: 'Single', questionType: 'single', is_correct: false, user_answer_ids: [51], answers_withheld: true,
					answers: [{ id: 51, text: 'Mine', was_selected: true }, { id: 52, text: 'Other', was_selected: false }] },
				{ questionId: 6, questionText: 'Multi', questionType: 'multi', is_correct: false, user_answer_ids: [61, 62], answers_withheld: true,
					answers: [{ id: 61, text: 'M1', was_selected: true }, { id: 62, text: 'M2', was_selected: true }, { id: 63, text: 'M3', was_selected: false }] },
			],
		}, questions)

		expect(vm.reviewLevel).toBe('wrong')
		expect(host.querySelector('[data-test="review-wrong-only"]')).not.toBeNull()
		const items = host.querySelectorAll('.review-item')
		expect(items).toHaveLength(2)
		expect(host.textContent).not.toContain('Correct:')
		// The multi-select detail marks only the own selection, nothing as correct or missed.
		expect(host.querySelectorAll('.ra-correct-selected, .ra-wrong-selected, .ra-correct-missed')).toHaveLength(0)
		expect(host.querySelectorAll('.ra-selected')).toHaveLength(2)
		// Right/wrong is said in words, not only by colour.
		expect([...host.querySelectorAll('[data-test="review-verdict"]')].map((e) => e.textContent.trim())).toEqual(['\u2717 Wrong', '\u2717 Wrong'])
	})

	it("level 'wrong': an open question shows no model answer and a PBQ no fake points", async () => {
		await finishWith({
			total_questions: 2, correct_answers: 1, score_percentage: 50, review_level: 'wrong',
			review: [
				{ questionId: 7, questionText: 'Open', questionType: 'open', is_correct: false, user_answer_ids: [], answers: [], answers_withheld: true },
				{ questionId: 8, questionText: 'Pbq', questionType: 'pbq', is_correct: true, user_answer_ids: { answers: {} }, answers: [], answers_withheld: true, is_pbq: true },
			],
		}, [
			{ id: 7, text: 'Open', question_type: 'open', answers: [] },
			{ id: 8, text: 'Pbq', question_type: 'pbq', pbq_subtype: 'ranking', answers: [] },
		])

		expect(host.textContent).not.toContain('Model answer')
		expect(host.textContent).not.toContain('0/0')
		expect([...host.querySelectorAll('[data-test="review-verdict"]')].map((e) => e.textContent.trim())).toEqual(['\u2717 Wrong', '\u2713 Correct'])
	})

	it("level 'score': only the score, no question is listed", async () => {
		const vm = await finishWith({
			total_questions: 2, correct_answers: 1, score_percentage: 50, review_level: 'score', review: [], review_withheld: true,
		}, questions)

		expect(vm.reviewLevel).toBe('score')
		expect(host.querySelector('[data-test="review-score-only"]')).not.toBeNull()
		expect(host.querySelectorAll('.review-item')).toHaveLength(0)
		expect(vm.resultsData.correct_answers).toBe(1)
		expect(host.textContent).not.toContain('running in this course')
		expect(host.textContent).not.toContain('Detailed Review')
	})

	it('full review keeps the correct answer', async () => {
		const vm = await finishWith({
			total_questions: 2, correct_answers: 0, score_percentage: 0, review_level: 'full',
			review: [{ questionId: 5, questionText: 'Single', questionType: 'single', is_correct: false, user_answer_ids: [51],
				correct_answer_ids: [52], correct_answer_texts: ['Other'],
				answers: [{ id: 51, text: 'Mine', is_correct: false, was_selected: true }, { id: 52, text: 'Other', is_correct: true, was_selected: false }] }],
		}, questions)

		expect(vm.reviewLevel).toBe('full')
		expect(host.textContent).toContain('Correct:')
		expect(host.querySelector('[data-test="review-wrong-only"]')).toBeNull()
	})
})
