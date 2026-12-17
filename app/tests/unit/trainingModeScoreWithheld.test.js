/**
 * While a graded exam runs on the pool, the server keeps the score of a finished training to
 * itself: score_percentage and correct_answers come back as null. The result screen must say so
 * instead of showing "null%" and "null out of n correct". A real score of 0 is still shown.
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
import { countUp } from '../../src/countUp.js'
import TrainingMode from '../../src/components/TrainingMode.vue'

const WITHHELD = 'The result is not shown while an exam on these questions is running.'

let app = null
let host = null

async function completeWith(result) {
	host = document.createElement('div')
	document.body.appendChild(host)
	let vm = null
	app = createApp({ render: () => h(TrainingMode, { poolId: 7, totalQuestions: 2, ref: (r) => { vm = r } }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await nextTick()
	vm.session = 3
	vm.questions = [{ id: 11, text: 'Q', question_type: 'single', answers: [{ id: 1, text: 'A' }, { id: 2, text: 'B' }] }]
	axios.post.mockResolvedValue({ data: result })
	await vm.completeSession()
	await nextTick()
	await nextTick()
	return vm
}

beforeEach(() => {
	vi.clearAllMocks()
})

afterEach(() => {
	app?.unmount()
	app = null
	host?.remove()
	host = null
})

describe('TrainingMode — a result the server withholds', () => {
	it('shows a neutral state instead of "null%" and "null out of n correct"', async () => {
		await completeWith({
			total_questions: 2, correct_answers: null, score_percentage: null, xp_earned: null,
			average_accuracy: null, is_personal_best: false, improvement: 0,
		})

		const text = host.textContent
		expect(text).toContain('Training Complete!')
		expect(text).toContain(WITHHELD)
		expect(text).not.toContain('null')
		expect(countUp).not.toHaveBeenCalled()
	})

	it('a real score of 0 is still shown', async () => {
		await completeWith({ total_questions: 2, correct_answers: 0, score_percentage: 0, xp_earned: 20 })

		const text = host.textContent
		expect(text).not.toContain(WITHHELD)
		expect(text).toContain('0%')
		expect(text).toContain('0 out of 2 correct')
	})
})
