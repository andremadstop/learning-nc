/**
 * Smaller findings of the design review: labels that say what is meant, and controls in reach.
 */
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'

const get = vi.hoisted(() => {
	const t = (_app, text, vars = {}) => Object.entries(vars || {}).reduce((s, [k, v]) => s.replace(`{${k}}`, v), text)
	globalThis.t = t
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
	return vi.fn()
})
vi.mock('@nextcloud/axios', () => ({ default: { get, post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))

import axios from '@nextcloud/axios'
import LeitnerMode from '../../src/components/LeitnerMode.vue'
import QuestionList from '../../src/components/QuestionList.vue'
import TrainingMode from '../../src/components/TrainingMode.vue'

const read = (name) => readFileSync(resolve(__dirname, '../../src/components', name), 'utf8')

beforeEach(() => {
	get.mockReset()
})

describe('question list', () => {
	it('is headed by the number of all its questions, not only those of the first page', async () => {
		get.mockImplementation(async (url) => (url.includes('/questions')
			? { data: { questions: [{ id: 1, text: 'A?', answers: [] }], total: 73 } }
			: { data: {} }))
		const host = document.createElement('div')
		const app = createApp(QuestionList, { poolId: 1, poolName: 'Fire safety' })
		app.config.globalProperties.t = globalThis.t
		app.config.globalProperties.n = globalThis.n
		app.config.warnHandler = () => {}
		app.mount(host)
		await vi.waitFor(() => expect(host.querySelector('.question-list-header h3').textContent).toBe('Fragen (73)'))
		app.unmount()
	})
})

describe('review and training', () => {
	it.each([[LeitnerMode, 'review'], [TrainingMode, 'training']])('a new question begins at the top of the screen', (component, ref) => {
		const scroll = vi.fn()
		const ctx = { $refs: { [ref]: { scrollIntoView: scroll } } }
		component.watch.questionOnScreen.handler.call(ctx, '')
		expect(scroll).not.toHaveBeenCalled()
		component.watch.questionOnScreen.handler.call(ctx, '1:7')
		expect(scroll).toHaveBeenCalledWith({ block: 'start' })
		// before the answer the page can be too short to scroll that far
		component.watch.answered.handler.call(ctx, false)
		expect(scroll).toHaveBeenCalledTimes(1)
		component.watch.answered.handler.call(ctx, true)
		expect(scroll).toHaveBeenCalledTimes(2)
	})

	it('answering does not count as a new question', () => {
		const review = LeitnerMode.computed.questionOnScreen
		const state = { started: true, showResults: false, currentIndex: 1, currentItem: { id: 7 } }
		expect(review.call({ ...state, answered: true })).toBe(review.call({ ...state, answered: false }))
		expect(review.call({ ...state, currentIndex: 2, currentItem: { id: 8 } })).not.toBe(review.call(state))
		expect(review.call({ ...state, showResults: true })).toBe('')
	})

	it('the review counts in words like the training', () => {
		expect(read('LeitnerMode.vue')).toContain("t('learning', 'Question {n} of {total}'")
	})

	it('repeats the solution only after a wrong answer', () => {
		expect(read('LeitnerMode.vue')).toContain('v-if="!lastAnswer || !getCorrectAnswer()" class="correct-answer-display"')
		expect(read('TrainingMode.vue')).toContain('v-if="isCorrect === false" class="correct-answer"')
	})

	it('training scrolls for the question and for its answer, and a withheld verdict is not "Incorrect"', async () => {
		const scroll = vi.fn()
		Element.prototype.scrollIntoView = scroll
		const question = { id: 7, text: 'A?', question_type: 'single', answers: [{ id: 1, text: 'Yes' }, { id: 2, text: 'No' }] }
		get.mockResolvedValue({ data: {} })
		axios.post.mockImplementation(async (url) => ({ data: url.endsWith('/start') ? { session_id: 5, questions: [question] } : { recorded: true, suppressed: true } }))
		const host = document.createElement('div')
		const app = createApp(TrainingMode, { poolId: 1 })
		app.config.globalProperties.t = globalThis.t
		app.config.globalProperties.n = globalThis.n
		app.config.warnHandler = () => {}
		const vm = app.mount(host)
		await vm.startTraining()
		await vi.waitFor(() => expect(host.querySelector('.answer-btn')).toBeTruthy())
		expect(scroll).toHaveBeenCalledTimes(1)
		expect(scroll.mock.contexts[0].className).toBe('training-active')
		host.querySelector('.answer-btn').click()
		await vi.waitFor(() => expect(host.querySelector('.answer-feedback')).toBeTruthy())
		expect(scroll).toHaveBeenCalledTimes(2)
		expect(host.querySelector('.answer-feedback').textContent).toContain('Correct answer hidden during active exam')
		expect(host.querySelector('.answer-feedback').textContent).not.toContain('Incorrect')
		app.unmount()
		delete Element.prototype.scrollIntoView
	})

	it.each(['LeitnerMode.vue', 'TrainingMode.vue'])('%s marks the right option not by colour alone', (name) => {
		expect(read(name)).toMatch(/v-if="isRightOption\(answer\)" class="answer-mark"/)
	})
})

describe('course areas', () => {
	it.each(['CourseTabTeilnehmer.vue', 'CourseTabLernraum.vue'])('%s names what the remove button does', (name) => {
		expect(read(name)).not.toMatch(/&times;\s*<\/NcButton>/)
	})

	it.each([['CourseTabVerwaltung.vue', 'verwaltung'], ['CourseTabKommunikation.vue', 'kommunikation']])('%s marks its sub-tab like the other areas', (name, area) => {
		const rule = (source, selector) => source.match(new RegExp(`\\.${selector}-pill\\.active \\{([^}]*)\\}`))[1]
		const background = (css) => css.match(/background: ([^;]*);/)[1]
		expect(background(rule(read(name), area))).toBe(background(rule(read('CourseTabTeilnehmer.vue'), 'teilnehmer')))
	})

	it('gives the certification fields a visible frame', () => {
		expect(read('CourseTabVerwaltung.vue')).toMatch(/\.cert-config-input \{[^}]*border: 1px solid var\(--color-border-maxcontrast\)/)
	})
})
