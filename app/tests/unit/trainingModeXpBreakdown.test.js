/**
 * Tester finding 216: the result said "+23 XP" while the account rose by 28, because 5 XP had been
 * booked with the correct answer. The result now names both parts and the sum.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../../src/confetti.js', () => ({ celebratePerfectSession: vi.fn(), celebrateStreak: vi.fn(), isStreakMilestone: vi.fn(() => false) }))
vi.mock('../../src/countUp.js', () => ({ countUp: vi.fn() }))
vi.mock('../../src/stores/virtuProfStore.js', () => ({ useOptionalVirtuProfStore: () => null }))

const { stub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, render: () => null } }),
	slotStub: (name, tag) => ({ default: { name, render() { return (globalThis.__h)(tag, {}, this.$slots.default?.()) } } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton', 'button'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'div'))
vi.mock('@nextcloud/vue/components/NcProgressBar', () => stub('NcProgressBar'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('../../src/components/BadgeUnlock.vue', () => stub('BadgeUnlock'))
vi.mock('../../src/components/QuestionScenario.vue', () => stub('QuestionScenario'))
vi.mock('../../src/components/QuestionHint.vue', () => stub('QuestionHint'))
vi.mock('../../src/components/RichFeedbackPanel.vue', () => stub('RichFeedbackPanel'))
vi.mock('../../src/components/QuestionMediaPlayer.vue', () => stub('QuestionMediaPlayer'))
vi.mock('../../src/components/LevelUpOverlay.vue', () => stub('LevelUpOverlay'))
vi.mock('../../src/components/PbqRenderer.vue', () => stub('PbqRenderer'))
vi.mock('../../src/components/QuestionLanguageSwitcher.vue', () => stub('QuestionLanguageSwitcher'))
vi.mock('../../src/components/AiConsentHint.vue', () => stub('AiConsentHint'))

globalThis.__h = h
globalThis.t = (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? vars[k] : m)) : text)
globalThis.n = (app, one, many, count) => (count === 1 ? one : many)

import axios from '@nextcloud/axios'
import TrainingMode from '../../src/components/TrainingMode.vue'

let app = null
let host = null

async function mountTraining() {
	host = document.createElement('div')
	document.body.appendChild(host)
	let vm = null
	app = createApp({ render: () => h(TrainingMode, { poolId: 7, totalQuestions: 4, ref: (r) => { vm = r } }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await nextTick()
	axios.post.mockResolvedValueOnce({ data: { session_id: 3, questions: [1, 2, 3, 4].map((id) => ({ id, text: 'Q' + id, question_type: 'single', answers: [{ id: 1, text: 'A' }] })) } })
	await vm.startTraining()
	return vm
}

const answer = (data) => axios.post.mockResolvedValueOnce({ data: { is_correct: true, ...data } })

async function complete(vm, xp) {
	axios.post.mockResolvedValueOnce({ data: { total_questions: 4, correct_answers: 1, score_percentage: 25, xp_earned: xp } })
	await vm.completeSession()
	await nextTick()
	return host.querySelector('.xp-earned')?.textContent.replace(/\s+/g, ' ').trim() ?? null
}

beforeEach(() => { vi.clearAllMocks() })
afterEach(() => { app?.unmount(); app = null; host?.remove() })

describe('TrainingMode: XP of the round', () => {
	it('names answers, completion and the sum', async () => {
		const vm = await mountTraining()
		answer({ xp_earned: 5 })
		await vm.submitPbqAnswer({})
		expect(await complete(vm, 23)).toBe('+28 XP 5 XP für richtige Antworten + 23 XP für den Abschluss')
	})

	it('adds up all four kinds of answers and starts again at 0', async () => {
		const vm = await mountTraining()
		for (const submit of [() => vm.submitAnswer(1), () => vm.submitMultiAnswer(), () => vm.submitOpenAnswer(), () => vm.submitPbqAnswer({})]) {
			answer({ xp_earned: 10 })
			await submit()
		}
		answer({ is_correct: undefined, suppressed: true })
		await vm.submitAnswer(1)
		expect(await complete(vm, 30)).toContain('+70 XP 40 XP')
		axios.post.mockResolvedValueOnce({ data: { session_id: 4, questions: [] } })
		await vm.startTraining()
		expect(vm.answerXp).toBe(0)
	})

	it('shows nothing for a skipped round, and nothing while the score is withheld', async () => {
		const vm = await mountTraining()
		expect(await complete(vm, 0)).toBeNull()
		vm.answerXp = 5
		expect(await complete(vm, null)).toBeNull()
	})
})
