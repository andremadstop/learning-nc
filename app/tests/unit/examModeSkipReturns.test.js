/**
 * A skipped exam question comes round again: skipping never submits the exam by itself, only the
 * learner does (or the deadline). An exam without open questions is still submitted automatically.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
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

const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div />' } }) }))
vi.mock('@nextcloud/vue/components/NcButton', async () => {
	const { h: hh } = await import('vue')
	return {
		default: {
			name: 'NcButton',
			emits: ['click'],
			props: { disabled: Boolean },
			render() { return hh('button', { class: 'nc-btn', disabled: this.disabled, onClick: () => this.$emit('click') }, this.$slots.default?.()) },
		},
	}
})
vi.mock('@nextcloud/vue/components/NcProgressBar', () => stub('NcProgressBar'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))
vi.mock('@nextcloud/vue/components/NcModal', async () => {
	const { h: hh } = await import('vue')
	return { default: { name: 'NcModal', emits: ['close', 'closing'], render() { return hh('div', { class: 'modal' }, this.$slots.default?.()) } } }
})
vi.mock('../../src/components/Certificate.vue', () => stub('Certificate'))
vi.mock('../../src/components/BadgeUnlock.vue', () => stub('BadgeUnlock'))
vi.mock('../../src/components/QuestionLanguageSwitcher.vue', () => stub('QuestionLanguageSwitcher'))
vi.mock('../../src/components/QuestionScenario.vue', () => stub('QuestionScenario'))

import ExamMode from '../../src/components/ExamMode.vue'
import axios from '@nextcloud/axios'

const pick = (id) => ({ id, text: `Question ${id}`, question_type: 'single', answers: [{ id: id * 10, text: `Yes ${id}` }, { id: id * 10 + 1, text: `No ${id}` }] })
const pbq = (id) => ({
	id,
	text: `Order ${id}`,
	question_type: 'pbq',
	pbq_subtype: 'ranking',
	pbq_config: { items: [{ id: 'a', text: 'First', correct_position: 1 }, { id: 'b', text: 'Second', correct_position: 2 }] },
	answers: [],
})

let host, app, confirm

beforeEach(() => {
	vi.clearAllMocks()
	// A native dialog would stop the countdown: the exam must never open one here.
	confirm = vi.fn(() => false)
	vi.stubGlobal('confirm', confirm)
	axios.post.mockImplementation((url) => Promise.resolve({ data: url.endsWith('/complete')
		? { total_questions: 2, correct_answers: 0, score_percentage: 0, review: [] }
		: {} }))
})

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.unstubAllGlobals()
})

async function openExam(questions) {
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
	vm.currentQuestionIndex = 0
	vm.screen = 'exam'
	await settle()
	return vm
}

async function settle() {
	for (let i = 0; i < 4; i++) await nextTick()
}

async function click(label) {
	const button = [...host.querySelectorAll('button')].find((b) => b.textContent.trim() === label)
	expect(button, label).toBeTruthy()
	button.click()
	await settle()
}

const current = (vm) => vm.questions[vm.currentQuestionIndex].id
const asked = () => host.querySelector('.end-exam-confirm') !== null
const submitted = () => axios.post.mock.calls.some(([url]) => url.endsWith('/complete') || url.endsWith('/submitBatch'))

describe('ExamMode: skipped questions', () => {
	it('answering the last question leads back to the skipped one instead of submitting', async () => {
		const vm = await openExam([pick(1), pick(2)])
		await click('Skip')
		expect(current(vm)).toBe(2)
		await click('Yes 2')
		expect(submitted()).toBe(false)
		expect(current(vm)).toBe(1)

		await click('Yes 1')
		await vi.waitFor(() => expect(submitted()).toBe(true))
		expect(asked()).toBe(false)
	})

	it('skipping the last question does not submit', async () => {
		const vm = await openExam([pick(1), pick(2)])
		await click('Yes 1')
		await click('Skip')
		expect(submitted()).toBe(false)
		expect(vm.screen).toBe('exam')
		expect(asked()).toBe(true)
	})

	it('the same with Enter', async () => {
		const vm = await openExam([pick(1), pick(2)])
		for (let i = 0; i < 3; i++) {
			vm.handleExamHotkeys({ key: 'Enter', target: document.body, preventDefault() {} })
			await settle()
		}
		expect(submitted()).toBe(false)
		expect(vm.screen).toBe('exam')
	})

	it('skipping the only open question again asks, and submits after a yes', async () => {
		await openExam([pick(1), pick(2)])
		await click('Yes 1')
		await click('Skip')
		host.querySelector('.end-exam-confirm button:last-child').click()
		await vi.waitFor(() => expect(submitted()).toBe(true))
		expect(axios.post.mock.calls.find(([url]) => url.endsWith('/submitBatch'))[1].answers).toEqual([{ questionId: 1, answerId: 10 }])
	})

	it('the open question does not hold up the submission at the deadline', async () => {
		vi.useFakeTimers()
		try {
			const vm = await openExam([pick(1), pick(2)])
			vm.timeLeftSeconds = 8
			vm.startTimer()
			await click('Yes 1')
			await click('Skip')
			expect(asked()).toBe(true)
			await vi.advanceTimersByTimeAsync(10000)
			expect(submitted()).toBe(true)
			expect(asked()).toBe(false)
			expect(confirm).not.toHaveBeenCalled()
		} finally {
			vi.useRealTimers()
		}
	})

	it('hotkeys do not answer behind the question', async () => {
		const vm = await openExam([pick(1), pick(2)])
		await click('Yes 1')
		await click('Skip')
		vm.handleExamHotkeys({ key: '1', target: document.body, preventDefault() {} })
		expect(vm.userAnswers[2]).toBeNull()
	})

	it('a skipped PBQ behaves the same: it comes back, and skipping it alone asks', async () => {
		const vm = await openExam([pbq(1), pick(2)])
		await click('Überspringen')
		await click('Yes 2')
		expect(current(vm)).toBe(1)
		await click('Überspringen')
		expect(asked()).toBe(true)
		expect(submitted()).toBe(false)
	})

	it('goes through all skipped questions, PBQ and others', async () => {
		const vm = await openExam([pbq(1), pbq(2), pick(3)])
		const seen = []
		for (const label of ['Überspringen', 'Überspringen', 'Skip', 'Überspringen', 'Überspringen', 'Skip']) {
			seen.push(current(vm))
			await click(label)
		}
		expect(seen).toEqual([1, 2, 3, 1, 2, 3])
		expect(submitted()).toBe(false)
	})
})
