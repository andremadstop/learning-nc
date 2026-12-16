/**
 * Submitting an exam, with the mounted component.
 *
 * - The server accepts at most 200 answers per batch request; a longer exam must be sent in parts.
 * - A failed submission must not show an invented result: the answers stay in the tab and the
 *   learner can try again.
 * - Answers the server refuses in the batch (other than "Already answered") must not be dropped
 *   silently: the exam is not completed until the learner decides.
 * - A resumed exam restores a stored PBQ answer as a PBQ answer.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
})

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../../src/confetti.js', () => ({ celebratePerfectSession: vi.fn() }))
vi.mock('../../src/countUp.js', () => ({ countUp: vi.fn() }))
vi.mock('../../src/stores/virtuProfStore.js', () => ({ useOptionalVirtuProfStore: () => null }))

const { stub, buttonStub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, template: '<div />' } }),
	buttonStub: () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button class="nc-button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }),
	slotStub: (name, cls) => ({ default: { name, template: `<div class="${cls}"><slot /></div>` } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => buttonStub())
vi.mock('@nextcloud/vue/components/NcProgressBar', () => stub('NcProgressBar'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'nc-note'))
vi.mock('@nextcloud/vue/components/NcModal', () => stub('NcModal'))
vi.mock('../../src/components/Certificate.vue', () => stub('Certificate'))
vi.mock('../../src/components/BadgeUnlock.vue', () => stub('BadgeUnlock'))
vi.mock('../../src/components/PbqRenderer.vue', () => stub('PbqRenderer'))
vi.mock('../../src/components/QuestionLanguageSwitcher.vue', () => stub('QuestionLanguageSwitcher'))
vi.mock('../../src/components/QuestionScenario.vue', () => stub('QuestionScenario'))

import axios from '@nextcloud/axios'
import ExamMode from '../../src/components/ExamMode.vue'

const START = '/apps/learning/api/training/start'
const BATCH = '/apps/learning/api/training/submitBatch'
const COMPLETE = '/apps/learning/api/training/complete'

function singleChoice(id) {
	return { id, text: `Question ${id}`, question_type: 'single', answers: [{ id: id * 10, text: 'A' }, { id: id * 10 + 1, text: 'B' }] }
}

function startPayload(questions, answered = undefined) {
	const now = Math.floor(Date.now() / 1000)
	return {
		session_id: 77,
		questions,
		resumed: answered !== undefined,
		time_limit_seconds: 3600,
		exam_deadline_at: now + 3600,
		server_time: now,
		started_at: now,
		attempt_no: 1,
		...(answered !== undefined ? { answered } : {}),
	}
}

const completeResult = { total_questions: 2, correct_answers: 2, score_percentage: 100, review: [] }

describe('ExamMode — submitting the answers', () => {
	let host, app, exam

	async function mountAndStart(questions, answered = undefined, props = {}) {
		axios.get.mockResolvedValue({ data: {} })
		host = document.createElement('div')
		document.body.appendChild(host)
		exam = ref(null)
		app = createApp({ render: () => h(ExamMode, { ref: exam, poolId: 3, totalQuestions: questions.length, ...props }) })
		app.config.globalProperties.t = globalThis.t
		app.config.warnHandler = () => {}
		app.mount(host)
		await nextTick()
		routePost({ [START]: () => ({ data: startPayload(questions, answered) }) })
		await exam.value.startExam({ kind: 'exam', questionCount: 0, timeLimitSeconds: 3600 })
		await nextTick()
		expect(exam.value.screen).toBe('exam')
		return exam.value
	}

	function routePost(routes) {
		axios.post.mockImplementation(async (url, body) => {
			const handler = routes[url]
			if (!handler) throw new Error(`unexpected POST ${url}`)
			return handler(body)
		})
	}

	function callsTo(url) {
		return axios.post.mock.calls.filter(([u]) => u === url)
	}

	function buttonLabelled(label) {
		return Array.from(host.querySelectorAll('button')).find((b) => b.textContent.trim() === label) || null
	}

	beforeEach(() => {
		vi.clearAllMocks()
		localStorage.clear()
	})

	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	it('sends more than 200 answers in parts of at most 200 and then completes the exam', async () => {
		const questions = Array.from({ length: 250 }, (_, i) => singleChoice(i + 1))
		const vm = await mountAndStart(questions)
		for (const q of questions) vm.userAnswers[q.id] = q.answers[0].id

		routePost({
			[BATCH]: (body) => {
				if (body.answers.length > 200) {
					const err = new Error('Request failed with status code 400')
					err.response = { status: 400, data: { error: 'Batch too large (max 200)' } }
					throw err
				}
				return { data: body.answers.map((a) => ({ questionId: a.questionId, recorded: true, suppressed: true })) }
			},
			[COMPLETE]: () => ({ data: { ...completeResult, total_questions: 250, correct_answers: 250 } }),
		})
		await vm.finishExam()
		await nextTick()

		const batches = callsTo(BATCH)
		expect(batches.length).toBe(2)
		for (const [, body] of batches) expect(body.answers.length).toBeLessThanOrEqual(200)
		const sent = batches.flatMap(([, body]) => body.answers.map((a) => a.questionId))
		expect(new Set(sent).size).toBe(250)
		expect(callsTo(COMPLETE).length).toBe(1)
		expect(vm.screen).toBe('results')
		expect(vm.resultsData.correct_answers).toBe(250)
	})

	it('a failed submission shows no invented result, keeps the answers and offers to try again', async () => {
		const vm = await mountAndStart([singleChoice(1), singleChoice(2)])
		vm.userAnswers[1] = 10
		vm.userAnswers[2] = 21

		routePost({
			[BATCH]: () => {
				const err = new Error('Request failed with status code 500')
				err.response = { status: 500, data: {} }
				throw err
			},
			[COMPLETE]: () => ({ data: completeResult }),
		})
		await vm.finishExam()
		await nextTick()

		expect(callsTo(COMPLETE).length).toBe(0)
		expect(vm.resultsData).toBeNull()
		expect(host.querySelector('.results-summary')).toBeNull()
		expect(host.textContent).not.toContain('0%')
		expect(vm.userAnswers).toEqual({ 1: 10, 2: 21 })
		// The tab keeps the exam lock, so the retry is not blocked by another tab.
		expect(localStorage.getItem('learning_exam_lock_77')).not.toBeNull()
		const retry = buttonLabelled('Try again')
		expect(retry).not.toBeNull()

		routePost({
			[BATCH]: (body) => ({ data: body.answers.map((a) => ({ questionId: a.questionId, recorded: true, suppressed: true })) }),
			[COMPLETE]: () => ({ data: completeResult }),
		})
		retry.click()
		await vi.waitFor(() => expect(vm.resultsData).not.toBeNull())
		await nextTick()
		expect(vm.screen).toBe('results')
		expect(vm.resultsData.score_percentage).toBe(100)
		expect(host.querySelector('.results-summary')).not.toBeNull()
		expect(localStorage.getItem('learning_exam_lock_77')).toBeNull()
	})

	it('a failed completion shows no invented result either', async () => {
		const vm = await mountAndStart([singleChoice(1), singleChoice(2)])
		vm.userAnswers[1] = 10

		routePost({
			[BATCH]: (body) => ({ data: body.answers.map((a) => ({ questionId: a.questionId, recorded: true, suppressed: true })) }),
			[COMPLETE]: () => {
				const err = new Error('Request failed with status code 429')
				err.response = { status: 429, data: {} }
				throw err
			},
		})
		await vm.finishExam()
		await nextTick()

		expect(vm.resultsData).toBeNull()
		expect(host.querySelector('.results-summary')).toBeNull()
		expect(buttonLabelled('Try again')).not.toBeNull()
	})

	it('an answer the server refuses is not dropped silently: the exam is not completed until the learner decides', async () => {
		const vm = await mountAndStart([singleChoice(1), singleChoice(2)])
		vm.userAnswers[1] = 10
		vm.userAnswers[2] = 21

		routePost({
			[BATCH]: () => ({ data: [{ questionId: 1, error: 'Answer not found' }, { questionId: 2, recorded: true, suppressed: true }] }),
			[COMPLETE]: () => ({ data: completeResult }),
		})
		await vm.finishExam()
		await nextTick()

		expect(callsTo(COMPLETE).length).toBe(0)
		expect(vm.resultsData).toBeNull()
		// Question 1 is the first question of the exam.
		expect(host.textContent).toContain('The server did not accept the answers to these questions: 1.')
		const anyway = buttonLabelled('Submit without these answers')
		expect(anyway).not.toBeNull()

		anyway.click()
		await vi.waitFor(() => expect(vm.resultsData).not.toBeNull())
		expect(vm.screen).toBe('results')
		expect(callsTo(COMPLETE).length).toBe(1)
		// The accepted answer is not sent again, the refused one is given up.
		expect(callsTo(BATCH).length).toBe(1)
	})

	it('a session the server already closed goes straight to its stored result', async () => {
		const vm = await mountAndStart([singleChoice(1)])
		vm.userAnswers[1] = 10

		routePost({
			[BATCH]: () => {
				const err = new Error('Request failed with status code 400')
				err.response = { status: 400, data: { error: 'Session already completed' } }
				throw err
			},
			[COMPLETE]: () => ({ data: { ...completeResult, total_questions: 1, correct_answers: 0, score_percentage: 0 } }),
		})
		await vm.finishExam()
		await nextTick()

		expect(callsTo(COMPLETE).length).toBe(1)
		expect(vm.screen).toBe('results')
		expect(vm.resultsData.total_questions).toBe(1)
	})

	it('a retry after a failure finds the session closed and fetches its stored result', async () => {
		const vm = await mountAndStart([singleChoice(1)])
		vm.userAnswers[1] = 10

		routePost({
			[BATCH]: () => {
				const err = new Error('Request failed with status code 500')
				err.response = { status: 500, data: {} }
				throw err
			},
			[COMPLETE]: () => ({ data: completeResult }),
		})
		await vm.finishExam()
		await nextTick()
		expect(vm.screen).toBe('submit-error')
		expect(callsTo(COMPLETE).length).toBe(0)

		routePost({
			[BATCH]: () => {
				const err = new Error('Request failed with status code 400')
				err.response = { status: 400, data: { error: 'Session already completed' } }
				throw err
			},
			[COMPLETE]: () => ({ data: { ...completeResult, total_questions: 1, correct_answers: 1, score_percentage: 100 } }),
		})
		buttonLabelled('Try again').click()
		await vi.waitFor(() => expect(vm.resultsData).not.toBeNull())
		expect(callsTo(COMPLETE).length).toBe(1)
		expect(vm.screen).toBe('results')
		expect(vm.resultsData.score_percentage).toBe(100)
	})

	it('a result the server stored but could not return is not invented: an error with a retry that fetches it', async () => {
		const vm = await mountAndStart([singleChoice(1), singleChoice(2)])
		// The read-only tab at the deadline: finishExam() would return at once, the retry must not use it.
		vm.lockedAtDeadline = true

		routePost({
			[COMPLETE]: () => {
				const err = new Error('Request failed with status code 429')
				err.response = { status: 429, data: {} }
				throw err
			},
		})
		await vm.fetchCompletedResultOnly(true)
		await nextTick()

		expect(vm.resultsData).toBeNull()
		expect(vm.screen).toBe('submit-error')
		expect(host.querySelector('.results-summary')).toBeNull()
		expect(host.textContent).not.toContain('0%')
		expect(host.textContent).toContain('The exam is finished, but its result could not be loaded. Please try again.')
		expect(host.textContent).not.toContain('Your answers could not be submitted')
		const retry = buttonLabelled('Try again')
		expect(retry).not.toBeNull()

		routePost({ [COMPLETE]: () => ({ data: { ...completeResult, score_percentage: 50, correct_answers: 1 } }) })
		retry.click()
		await vi.waitFor(() => expect(vm.resultsData).not.toBeNull())
		await nextTick()
		expect(callsTo(BATCH).length).toBe(0)
		expect(callsTo(COMPLETE).length).toBe(2) // the failed call and the retry
		expect(vm.screen).toBe('results')
		expect(vm.resultsData.score_percentage).toBe(50)
		expect(vm.resultsData.timed_out).toBe(true)
	})

	it('while the answers are sent, the result screen offers no "Retake Exam" and a retake does nothing', async () => {
		const vm = await mountAndStart([singleChoice(1)])
		vm.userAnswers[1] = 10

		let release
		const pending = new Promise((resolve) => { release = resolve })
		routePost({
			[BATCH]: async (body) => {
				await pending
				return { data: body.answers.map((a) => ({ questionId: a.questionId, recorded: true, suppressed: true })) }
			},
			[COMPLETE]: () => ({ data: completeResult }),
		})
		const finishing = vm.finishExam()
		await nextTick()
		expect(vm.isLoading).toBe(true)
		expect(vm.screen).toBe('results')
		expect(buttonLabelled('Retake Exam')).toBeNull()

		vm.retakeExam()
		expect(vm.screen).toBe('results')
		expect(vm.session).toBe(77)

		release()
		await finishing
		await nextTick()
		expect(vm.resultsData.score_percentage).toBe(100)
		const [[, body]] = callsTo(COMPLETE)
		expect(body.sessionId).toBe(77)
	})

	it('the error screen has a way back', async () => {
		const emitted = []
		const vm = await mountAndStart([singleChoice(1)], undefined, { onBack: () => emitted.push('back') })
		vm.userAnswers[1] = 10
		routePost({
			[BATCH]: () => {
				const err = new Error('Request failed with status code 500')
				err.response = { status: 500, data: {} }
				throw err
			},
		})
		await vm.finishExam()
		await nextTick()
		expect(vm.screen).toBe('submit-error')
		const back = buttonLabelled('Back')
		expect(back).not.toBeNull()
		back.click()
		expect(emitted).toEqual(['back'])
	})

	it('"Already answered" counts as accepted', async () => {
		const vm = await mountAndStart([singleChoice(1)])
		vm.userAnswers[1] = 10

		routePost({
			[BATCH]: () => ({ data: [{ questionId: 1, error: 'Already answered' }] }),
			[COMPLETE]: () => ({ data: completeResult }),
		})
		await vm.finishExam()

		expect(callsTo(COMPLETE).length).toBe(1)
		expect(vm.screen).toBe('results')
	})

	it('a resumed exam restores a stored PBQ answer as a PBQ answer', async () => {
		const pbq = { id: 5, text: 'Order the steps', question_type: 'pbq', pbq_subtype: 'ranking', answers: [] }
		const vm = await mountAndStart([pbq, singleChoice(1)], { 5: { pbq: true, answers: { a: 'x' } } })

		expect(vm.pbqAnswers[5]).toEqual({ a: 'x' })
		expect(vm.userAnswers[5]).toBe('pbq_submitted')

		routePost({
			[BATCH]: (body) => ({ data: body.answers.map((a) => ({ questionId: a.questionId, error: 'Already answered' })) }),
			[COMPLETE]: () => ({ data: completeResult }),
		})
		await vm.finishExam()

		const [[, body]] = callsTo(BATCH)
		expect(body.answers).toEqual([{ questionId: 5, pbqAnswers: { a: 'x' } }])
	})
})
