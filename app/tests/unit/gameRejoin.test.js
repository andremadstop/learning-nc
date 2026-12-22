/**
 * Tester findings 211 and 226: participants return to a running duel or gameshow through
 * "Beitreten", refusals are translated, and the waiting note no longer covers the question.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div><slot /></div>' } }) }))
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))
vi.mock('@nextcloud/vue/components/NcProgressBar', () => stub('NcProgressBar'))
vi.mock('../../src/components/QuestionLanguageSwitcher.vue', () => stub('QuestionLanguageSwitcher'))
vi.mock('../../src/components/QuestionScenario.vue', () => stub('QuestionScenario'))
vi.mock('../../src/utils/sse-client.js', () => ({ createSseClient: vi.fn(() => ({ start() {}, stop() {}, close() {}, connect() {}, disconnect() {} })) }))
vi.mock('../../src/stores/virtuProfStore.js', () => ({ useOptionalVirtuProfStore: () => null }))
vi.mock('../../src/confetti.js', () => ({ celebrateGameshowWin: vi.fn() }))

import axios from '@nextcloud/axios'
import DuelMode from '../../src/components/DuelMode.vue'
import GameshowMode from '../../src/components/GameshowMode.vue'
import { gameErrorText } from '../../src/utils/gameErrorText.js'

globalThis.t = (app, text) => text

const question = { id: 11, text: 'Was ist ein Port?', answers: [{ id: 1, text: 'A' }, { id: 2, text: 'B' }] }
const duel = (over = {}) => ({
	code: 'abc123', status: 'active', my_role: 'creator', creator: { user_id: 'alice', display_name: 'Alice' }, opponent: { user_id: 'bob', display_name: 'Bob' },
	creator_score: 1, opponent_score: 0, current_question_index: 1, total_questions: 3, current_question: question, my_answered: false, ...over,
})
const show = (over = {}, me = {}) => ({
	code: 'abc123', status: 'active', mode: 'sprint', my_slot: 0, current_question_index: 1, num_questions: 3, total_questions: 3,
	question_started_at: Date.now() - 2000, server_time: Date.now(), current_question: question,
	players: [
		{ user_id: 'alice', display_name: 'Alice', slot: 0, score: 300, lives: 3, is_removed: false, answered: false, ...me },
		{ user_id: 'bob', display_name: 'Bob', slot: 1, score: 0, lives: 3, is_removed: false, answered: false },
	], ...over,
})

let unmount
function mount(Component, props = {}) {
	axios.get.mockResolvedValue({ data: [] })
	const el = document.createElement('div')
	document.body.appendChild(el)
	const app = createApp(Component, { courseId: 5, ...props })
	app.config.globalProperties.t = (_a, s) => s
	app.config.warnHandler = () => {}
	const vm = app.mount(el)
	vm.startPolling = () => {}
	unmount = () => { app.unmount(); el.remove() }
	return { vm, el }
}

beforeEach(() => { vi.clearAllMocks(); localStorage.clear() })
afterEach(() => { unmount?.(); unmount = null })

describe.each([
	['DuelMode', DuelMode, 'joinDuel', duel, { my_answered: true }, {}, 'Warte auf Gegner...'],
	['GameshowMode', GameshowMode, 'joinGame', show, {}, { answered: true }, 'Warte auf andere Spieler...'],
])('%s', (_name, Component, join, make, answeredState, answeredMe, waiting) => {
	async function joinWith(data) {
		const m = mount(Component)
		axios.post.mockResolvedValue({ data })
		m.vm.joinCode = 'abc123'
		await m.vm[join]()
		await m.vm.$nextTick()
		return m
	}

	it('brings a participant back to the open question', async () => {
		const { vm, el } = await joinWith(make())
		expect(vm.phase).toBe('question')
		expect(vm.hasAnswered).toBe(false)
		// The line is there and empty, so a screen reader announces the text that appears in it
		expect(el.querySelector('[role="status"].waiting-note').textContent).toBe('')
	})

	it('shows the waiting line below a question that was already answered', async () => {
		const { vm, el } = await joinWith(make(answeredState, answeredMe))
		expect(vm.hasAnswered).toBe(true)
		const note = el.querySelector('.waiting-note')
		expect(note.getAttribute('role')).toBe('status')
		expect(note.textContent).toBe(waiting)
		const text = el.querySelector('.question-text')
		expect(text.textContent).toContain('Was ist ein Port?')
		expect(text.compareDocumentPosition(note) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
		expect(el.querySelector('.waiting-overlay')).toBeNull()
	})

	it('shows the result of a game that ended meanwhile', async () => {
		for (const status of ['finished', 'expired']) {
			const { vm } = await joinWith(make({ status, current_question: null }))
			expect(vm.phase).toBe(status)
			unmount()
			unmount = null
		}
	})

	it('translates a refusal', async () => {
		const { vm } = mount(Component)
		axios.post.mockRejectedValue({ response: { data: { error: 'Session is no longer open for joining' } } })
		vm.joinCode = 'abc123'
		await vm[join]()
		expect(vm.error).toBe('Diese Partie läuft schon oder ist beendet. Neue Mitspielende können nicht mehr beitreten.')
	})
})

describe('verdict of an answer given before the reload', () => {
	it('DuelMode: takes it from the points', async () => {
		const { vm } = mount(DuelMode)
		axios.post.mockResolvedValue({ data: duel({ my_answered: true }) })
		vm.joinCode = 'abc123'
		await vm.joinDuel()
		vm.applyStateTransitions(duel({ current_question_index: 2, creator_score: 3 }))
		expect(vm.phase).toBe('feedback')
		expect(vm.answeredCorrect).toBe(true)
	})

	it('GameshowMode: takes it from the points, in elimination from the lives', async () => {
		for (const [mode, me, correct] of [['sprint', { score: 400 }, true], ['sprint', {}, false], ['elimination', {}, true], ['elimination', { lives: 2 }, false]]) {
			const { vm } = mount(GameshowMode, { mode })
			axios.post.mockResolvedValue({ data: show({ mode }, { answered: true }) })
			vm.joinCode = 'abc123'
			await vm.joinGame()
			vm.applyStateTransitions(show({ mode, current_question_index: 2 }, me))
			expect(vm.answeredCorrect, mode + JSON.stringify(me)).toBe(correct)
			vm.cancelGame()
			unmount()
			unmount = null
		}
	})
})

describe('a reload with the stored code', () => {
	it.each([
		['DuelMode', DuelMode, 'loadExistingDuel', () => duel({ my_answered: true })],
		['GameshowMode', GameshowMode, 'recoverSession', () => show({}, { answered: true })],
	])('%s waits on a question that was already answered', async (_name, Component, load, make) => {
		const { vm } = mount(Component)
		axios.get.mockResolvedValue({ data: make() })
		await vm[load]('abc123')
		expect(vm.phase).toBe('question')
		expect(vm.hasAnswered).toBe(true)
	})
})

describe('gameErrorText', () => {
	it('falls back for a server fault or no message and keeps an unknown message', () => {
		const err = (error) => ({ response: { data: { error } } })
		expect(gameErrorText(err('Internal error'), 'F')).toBe('F')
		expect(gameErrorText(undefined, 'F')).toBe('F')
		expect(gameErrorText(err('toString'), 'F')).toBe('toString')
		expect(gameErrorText(err('Not found'), 'F')).toBe('Diese Partie gibt es nicht oder nicht mehr. Prüfe den Code.')
	})
})
