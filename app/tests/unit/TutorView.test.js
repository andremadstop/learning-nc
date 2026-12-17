import { describe, expect, it, vi, beforeEach } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text)
})
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text),
	translate: (app, text) => text,
	translatePlural: (app, s, p, c) => (c === 1 ? s : p),
	n: (app, s, p, c) => (c === 1 ? s : p).replace('%n', String(c)),
	getLanguage: () => 'en',
	getCanonicalLocale: () => 'en-US',
	isRTL: () => false,
}))
vi.mock('../../src/services/TutorService.js', async () => {
	const actual = await vi.importActual('../../src/services/TutorService.js')
	return {
		...actual,
		getState: vi.fn(), startSession: vi.fn(), getSession: vi.fn(), callTool: vi.fn(),
		sendTurn: vi.fn(), selfAssess: vi.fn(), endSession: vi.fn(),
	}
})

import { mount, flush as flushPromises } from './helpers/mountLite.js'
import { createPinia, setActivePinia } from 'pinia'
import * as svc from '../../src/services/TutorService.js'
import { useVirtuProfStore } from '../../src/stores/virtuProfStore.js'
import { tutorReturn, setTutorReturn, clearTutorReturn } from '../../src/utils/tutorReturn.js'
import TutorView from '../../src/components/tutor/TutorView.vue'

const consent = vi.hoisted(() => ({ emit: null, source: null }))
vi.mock('../../src/components/AiConsentPrompt.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'AiConsentPrompt',
			props: ['source'],
			emits: ['granted', 'declined', 'unavailable'],
			setup(props, { emit }) {
				consent.emit = emit
				consent.source = props.source
				return () => h('div', { class: 'consent-stub' })
			},
		}),
	}
})
const mountView = (globals = {}) => mount(TutorView, { globals })
// the chips fetch suggest_material after some steps; those calls are asserted separately
const stepCalls = () => svc.callTool.mock.calls.filter((c) => c[2] !== 'suggest_material')
const stateOk = (extra = {}) => ({
	available: true, voice: {}, gamification_enabled: false, courses: [{ id: 1, name: 'Course' }], ...extra,
})
const env = (phase, extra = {}) => ({
	phase, format: phase, hints_left: 3, progress: { cards: 0, first_try: 0, target_cards: 5 }, ...extra,
})
const buttonByText = (w, text) => w.findAll('button').find((b) => b.text().includes(text))
const errorOf = (status, error) => Object.assign(new Error(error), { response: { status, data: { ok: false, error } } })

describe('TutorView', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		Object.values(svc).filter((f) => typeof f === 'function' && 'mockReset' in f).forEach((f) => f.mockReset())
	})

	async function startWalk(w) {
		svc.startSession.mockResolvedValue({ session: { id: 9, phase: 'idle', goal: { target_cards: 5, minutes: 20, due: 2, weak_objectives: ['net'] } } })
		await buttonByText(w, 'Start').trigger('click')
		await flushPromises()
	}

	it.each([
		['disabled', 'The tutor is switched off.', false],
		['ai_unavailable', 'The AI is not available right now.', false],
		['consent_required', 'needs your consent', true],
		['exam_active', 'A graded exam is running', true],
	])('off state %s shows one calm sentence and no start button; tab visibility %s', async (reason, text, visible) => {
		svc.getState.mockResolvedValue({ available: false, reason, voice: {}, gamification_enabled: false, courses: [] })
		const w = mountView()
		await flushPromises()
		expect(w.text()).toContain(text)
		expect(buttonByText(w, 'Start')).toBeUndefined()
		expect(w.emitted('availability-change')[0]).toEqual([visible])
	})

	it('goes recall -> options -> checked -> next card', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Why?', format: 'recall' } }, state: env('recall'),
		})
		await startWalk(w)
		expect(stepCalls()[0].slice(2)).toEqual(['next_card', {}])
		// recall: no options at all
		expect(w.find('.tutor-card__options').exists()).toBe(false)
		expect(w.text()).toContain('Answer in your own words')

		svc.callTool.mockResolvedValueOnce({
			name: 'check_answer', result: { stage: 'recall_noted', options: [{ key: 'A', text: 'one' }, { key: 'B', text: 'two' }] }, state: env('awaiting_answer'),
		})
		await w.find('textarea').setValue('my own idea')
		await w.find('form.tutor-card__free').trigger('submit')
		await flushPromises()
		expect(stepCalls()[1].slice(2)).toEqual(['check_answer', { answer: 'my own idea' }])
		expect(w.findAll('.tutor-card__option')).toHaveLength(2)

		// sure/unsure is mandatory
		await w.findAll('.tutor-card__option')[1].trigger('click')
		expect(buttonByText(w, 'Check answer').attributes('disabled')).toBeDefined()
		await buttonByText(w, 'Sure').trigger('click')
		svc.callTool.mockResolvedValueOnce({
			name: 'check_answer', result: { correct: true, chosen: ['B'], correct_keys: ['B'], rating: 3, next_review_days: 2 },
			state: env('checked', { progress: { cards: 1, first_try: 1, target_cards: 5 } }),
		})
		svc.getSession.mockResolvedValueOnce({
			session: { id: 9, phase: 'checked', goal: {} }, progress: { cards: 1, first_try: 1, target_cards: 5 },
			card: { questionId: 5, type: 'single', question: 'Why?', options: [
				{ id: 1, key: 'A', text: 'one', is_correct: false }, { id: 2, key: 'B', text: 'two', is_correct: true }] },
		})
		await buttonByText(w, 'Check answer').trigger('click')
		await flushPromises()
		expect(stepCalls()[2].slice(2)).toEqual(['check_answer', { answer: 'B', confidence: 'sure' }])
		expect(w.findAll('.tutor-card__option--correct')).toHaveLength(1)
		expect(buttonByText(w, 'I had it')).toBeUndefined()

		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 6, type: 'single', question: 'Next?', format: 'awaiting_answer', options: [{ key: 'A', text: 'x' }] } }, state: env('awaiting_answer'),
		})
		await buttonByText(w, 'Next card').trigger('click')
		await flushPromises()
		expect(stepCalls()[3].slice(2)).toEqual(['next_card', {}])
		expect(w.text()).toContain('Next?')
		expect(buttonByText(w, 'Next card')).toBeUndefined()
	})

	it('self-assessment appears only in needs_review, then Next card', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 7, type: 'open', question: 'Explain.', format: 'open_input' } }, state: env('open_input'),
		})
		await startWalk(w)
		expect(buttonByText(w, 'I had it')).toBeUndefined()
		svc.callTool.mockResolvedValueOnce({
			name: 'check_answer', result: { needs_review: true, model_answer: 'The model answer.', explanation: null }, state: env('needs_review'),
		})
		await w.find('textarea').setValue('my explanation')
		await w.find('form.tutor-card__free').trigger('submit')
		await flushPromises()
		expect(w.text()).toContain('The model answer.')
		svc.selfAssess.mockResolvedValue({ result: { rating: 3, next_review_days: 4 }, state: env('checked') })
		await buttonByText(w, 'I had it').trigger('click')
		await flushPromises()
		expect(svc.selfAssess).toHaveBeenCalledWith(9, 'had_it')
		expect(buttonByText(w, 'I had it')).toBeUndefined()
		expect(buttonByText(w, 'Next card')).toBeTruthy()
	})

	it('423 locks the view with the exam sentence', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.startSession.mockRejectedValue(errorOf(423, 'exam_active'))
		await buttonByText(w, 'Start').trigger('click')
		await flushPromises()
		expect(w.text()).toContain('A graded exam is running. The tutor pauses until it is finished.')
		expect(buttonByText(w, 'Start')).toBeUndefined()
	})

	it('403 opens the consent dialog and repeats the action once consent is granted', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.startSession.mockRejectedValueOnce(errorOf(403, 'consent_required'))
		await buttonByText(w, 'Start').trigger('click')
		await flushPromises()
		expect(w.find('.consent-stub').exists()).toBe(true)
		expect(consent.source).toBe('dialog')

		svc.startSession.mockResolvedValueOnce({ session: { id: 3, phase: 'idle', goal: {} } })
		svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 1, type: 'single', question: 'Q1', format: 'recall' } }, state: env('recall') })
		consent.emit('granted', { written: true })
		await flushPromises()
		expect(svc.startSession).toHaveBeenCalledTimes(2)
		expect(w.find('.consent-stub').exists()).toBe(false)
		expect(w.text()).toContain('Q1')
	})

	describe('a 403 that the consent dialog cannot fix', () => {
		async function withCard(w) {
			svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q', format: 'recall' } }, state: env('recall') })
			await startWalk(w)
			svc.callTool.mockClear()
		}

		it('course_closed ends the session with a notice instead of opening the consent dialog', async () => {
			svc.getState.mockResolvedValue(stateOk())
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.endSession.mockRejectedValueOnce(errorOf(403, 'course_closed'))
			await buttonByText(w, 'End session').trigger('click')
			await flushPromises()
			expect(w.find('.consent-stub').exists()).toBe(false)
			expect(w.text()).toContain('The tutor is no longer available in this course. The session has ended.')
			expect(w.find('.tutor-card').exists()).toBe(false)
			expect(buttonByText(w, 'Start')).toBeDefined()
			expect(svc.getState).toHaveBeenCalledTimes(2)
		})

		it('retries at most once after a grant: a second consent_required ends the session, no loop', async () => {
			// the server still offers the session, yet refuses it (e.g. stale consent epoch)
			svc.getState.mockResolvedValue(stateOk({ open_session: { id: 9 } }))
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.callTool.mockRejectedValue(errorOf(403, 'consent_required'))
			await buttonByText(w, 'Hint').trigger('click')
			await flushPromises()
			expect(w.find('.consent-stub').exists()).toBe(true)
			consent.emit('granted', { written: false })
			await flushPromises()
			expect(stepCalls()).toHaveLength(2)
			expect(w.find('.consent-stub').exists()).toBe(false)
			expect(w.text()).toContain('This tutor session has ended. You can start a new one.')
			expect(w.find('.tutor-card').exists()).toBe(false)
		})

		it('does not retry on a session the server no longer offers after the grant', async () => {
			svc.getState.mockResolvedValueOnce(stateOk()).mockResolvedValueOnce(stateOk())
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.callTool.mockRejectedValueOnce(errorOf(403, 'consent_required'))
			await buttonByText(w, 'Hint').trigger('click')
			await flushPromises()
			svc.getState.mockResolvedValue(stateOk())
			consent.emit('granted', { written: false })
			await flushPromises()
			expect(stepCalls()).toHaveLength(1)
			expect(w.text()).toContain('This tutor session has ended. You can start a new one.')
		})

		it('404 not_found during a session (scope gone, e.g. pool now locked) ends it instead of failing on every action', async () => {
			svc.getState.mockResolvedValue(stateOk())
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.callTool.mockRejectedValueOnce(errorOf(404, 'not_found'))
			await buttonByText(w, 'Hint').trigger('click')
			await flushPromises()
			expect(w.find('.consent-stub').exists()).toBe(false)
			expect(w.text()).toContain('This tutor session has ended. You can start a new one.')
			expect(w.find('.tutor-card').exists()).toBe(false)
		})

		it('a mid-session consent_required is fixed by one grant when the server still offers the session', async () => {
			svc.getState.mockResolvedValue(stateOk({ open_session: { id: 9 } }))
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.callTool.mockRejectedValueOnce(errorOf(403, 'consent_required'))
			await buttonByText(w, 'Hint').trigger('click')
			await flushPromises()
			expect(w.find('.consent-stub').exists()).toBe(true)
			svc.callTool.mockResolvedValueOnce({ name: 'give_hint', result: { level: 1, text: 'Think about ports.' }, state: env('recall') })
			consent.emit('granted', { written: true })
			await flushPromises()
			expect(stepCalls()).toHaveLength(2)
			expect(w.find('.consent-stub').exists()).toBe(false)
			expect(w.text()).not.toContain('This tutor session has ended.')
			expect(w.find('.tutor-card').exists()).toBe(true)
		})

		it('409 session_closed ends the session instead of refreshing the card', async () => {
			svc.getState.mockResolvedValue(stateOk())
			const w = mountView()
			await flushPromises()
			await withCard(w)
			svc.callTool.mockRejectedValueOnce(errorOf(409, 'session_closed'))
			await buttonByText(w, 'Hint').trigger('click')
			await flushPromises()
			expect(svc.getSession).not.toHaveBeenCalled()
			expect(w.text()).toContain('This tutor session has ended. You can start a new one.')
		})
	})

	it('503 and 429 show a notice and keep the session usable', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.startSession.mockRejectedValueOnce(errorOf(503, 'ai_unavailable'))
		await buttonByText(w, 'Start').trigger('click')
		await flushPromises()
		expect(w.text()).toContain('The AI is not available right now.')
		svc.startSession.mockRejectedValueOnce(errorOf(429, 'rate_limit'))
		await buttonByText(w, 'Start').trigger('click')
		await flushPromises()
		expect(w.text()).toContain('Please wait a moment.')
	})

	it('XP appears only with gamification on', async () => {
		for (const [on, expected] of [[true, true], [false, false]]) {
			svc.getState.mockResolvedValue(stateOk({ gamification_enabled: on }))
			svc.callTool.mockReset()
			const w = mountView()
			await flushPromises()
			svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q', format: 'awaiting_answer', options: [{ key: 'A', text: 'one' }] } }, state: env('awaiting_answer') })
			await startWalk(w)
			await w.findAll('.tutor-card__option')[0].trigger('click')
			await buttonByText(w, 'Sure').trigger('click')
			svc.callTool.mockResolvedValueOnce({ name: 'check_answer', result: { correct: true, chosen: ['A'], xp: 8 }, state: env('checked') })
			svc.getSession.mockResolvedValueOnce({ session: { id: 9, phase: 'checked', goal: {} }, progress: {}, card: { questionId: 5, type: 'single', question: 'Q', options: [{ id: 1, key: 'A', text: 'one', is_correct: true }] } })
			await buttonByText(w, 'Check answer').trigger('click')
			await flushPromises()
			expect(w.text().includes('+8 XP')).toBe(expected)
		}
	})

	it('a hint request through the dialogue is shown once and costs no second tool call', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q', format: 'awaiting_answer', options: [{ key: 'A', text: 'one' }, { key: 'B', text: 'two' }] } }, state: env('awaiting_answer') })
		await startWalk(w)
		svc.sendTurn.mockResolvedValue({
			reply: { text: 'Focus on the word FIRST.', source: 'template' },
			routed_tool: { name: 'give_hint', result: { level: 1, kind: 'strategy', text: 'Focus on the word FIRST.', hints_left: 2 } },
			state: env('awaiting_answer', { hints_left: 2 }), rag_sources: [],
		})
		await w.find('.tutor-composer textarea').setValue('give me a hint')
		await w.find('form.tutor-composer').trigger('submit')
		await flushPromises()
		const body = svc.sendTurn.mock.calls[0][1]
		expect(Object.keys(body).sort()).toEqual(['callId', 'history', 'message'])
		expect(w.findAll('.tutor-transcript__entry--tutor')).toHaveLength(1)
		expect(buttonByText(w, 'Hint (2 left)')).toBeTruthy()
	})

	it('an exam starting elsewhere ends the session locally', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const store = useVirtuProfStore()
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q', format: 'recall' } }, state: env('recall') })
		await startWalk(w)
		store.examMode = true
		await flushPromises()
		expect(w.text()).toContain('A graded exam is running')
		expect(w.find('.tutor-card').exists()).toBe(false)
	})

	it('says plainly that the tutor is an AI whose answers can be wrong, and labels its lines as AI', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		expect(w.find('.tutor-view__ai-note').text()).toBe('AI tutor — answers can be wrong.')
		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q?', options: [{ key: 'A', text: 'one' }] } }, state: env('awaiting_answer'),
		})
		await startWalk(w)
		svc.sendTurn.mockResolvedValue({ reply: { text: 'Hello.' }, state: env('awaiting_answer') })
		await w.find('.tutor-composer textarea').setValue('Hi')
		await w.find('form.tutor-composer').trigger('submit')
		await flushPromises()
		expect(w.find('.tutor-transcript__entry--tutor .tutor-transcript__who').text()).toBe('AI tutor')
	})

	it('links to "What the tutor knows about me" in the settings (S20), only while the tutor is available', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const push = vi.fn()
		const w = mountView({ $router: { push } })
		await flushPromises()
		const link = buttonByText(w, 'What the tutor knows about me')
		expect(link).toBeTruthy()
		await link.trigger('click')
		expect(push).toHaveBeenCalledWith({ name: 'settings', query: { section: 'tutor-profile' } })
		svc.getState.mockResolvedValue({ available: false, reason: 'disabled', voice: {}, courses: [] })
		const off = mountView()
		await flushPromises()
		expect(buttonByText(off, 'What the tutor knows about me')).toBeUndefined()
	})

	it('no AI note while the tutor is unavailable', async () => {
		svc.getState.mockResolvedValue({ available: false, reason: 'disabled', voice: {}, courses: [] })
		const w = mountView()
		await flushPromises()
		expect(w.find('.tutor-view__ai-note').exists()).toBe(false)
	})

	it('puts card and conversation into one stage (side by side on wide screens)', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q?', options: [{ key: 'A', text: 'one' }] } }, state: env('awaiting_answer'),
		})
		await startWalk(w)
		svc.sendTurn.mockResolvedValue({ reply: { text: 'Hello.' }, state: env('awaiting_answer') })
		await w.find('.tutor-composer textarea').setValue('Hi')
		await w.find('form.tutor-composer').trigger('submit')
		await flushPromises()
		const stage = w.find('.tutor-view__stage')
		expect(stage.exists()).toBe(true)
		expect(stage.element.classList.contains('tutor-view__stage--split')).toBe(true)
		expect(stage.find('.tutor-card').exists()).toBe(true)
		expect(stage.find('.tutor-view__side .tutor-transcript').exists()).toBe(true)
		expect(w.find('.tutor-view').element.classList.contains('tutor-view--wide')).toBe(true)
	})

	it('drops the empty side column so the card uses the full width', async () => {
		svc.getState.mockResolvedValue(stateOk())
		svc.callTool.mockResolvedValue({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q?', options: [{ key: 'A', text: 'one' }] } }, state: env('awaiting_answer') })
		const w = mountView()
		await flushPromises()
		await startWalk(w)
		// stays mounted (live region) but collapsed
		expect(w.find('.tutor-view__side').element.classList.contains('tutor-view__side--empty')).toBe(true)
		expect(w.find('.tutor-view__stage').element.classList.contains('tutor-view__stage--split')).toBe(false)
	})

	it('does not use the two-column stage when no card is due', async () => {
		svc.getState.mockResolvedValue(stateOk())
		const w = mountView()
		await flushPromises()
		svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: null }, state: env('idle') })
		await startWalk(w)
		const stage = w.find('.tutor-view__stage')
		expect(stage.exists()).toBe(true)
		expect(stage.find('.tutor-card').exists()).toBe(false)
		expect(stage.element.classList.contains('tutor-view__stage--split')).toBe(false)
	})
	describe('material and ui actions', () => {
		const REF = 'm' + 'b'.repeat(32)
		const items = [{ ref: REF, kind: 'document', origin: 'course_material', title: 'Chapter 2', detail: null }]
		const card = (extra = {}) => ({ name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Q?', options: [{ key: 'A', text: 'one' }] } }, state: env('awaiting_answer'), ...extra })
		const suggest = (its = items) => ({ name: 'suggest_material', result: { items: its }, state: env('awaiting_answer') })
		const docAction = { type: 'open_document', label: 'Chapter 2', target: { origin: 'course_material', title: 'Chapter 2', chapter: 'Ch', excerpt: 'Shown excerpt', url: null, file_type: null } }
		const shown = (ui) => ({ name: 'show_material', result: { ui_action: ui }, state: env('awaiting_answer') })

		beforeEach(() => clearTutorReturn())

		async function withCard(globals) {
			svc.getState.mockResolvedValue(stateOk())
			const w = mountView(globals)
			await flushPromises()
			svc.callTool.mockResolvedValueOnce(card()).mockResolvedValueOnce(suggest())
			await startWalk(w)
			return w
		}

		it('asks for suggestions after a card and shows the chips', async () => {
			const w = await withCard()
			expect(svc.callTool.mock.calls[1].slice(2)).toEqual(['suggest_material', {}])
			expect(w.text()).toContain('Material for this card')
			expect(w.text()).toContain('Chapter 2')
		})

		it('a chip click shows the material panel through show_material', async () => {
			const w = await withCard()
			svc.callTool.mockResolvedValueOnce(shown(docAction))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises(); await flushPromises()
			expect(svc.callTool.mock.calls[2].slice(2)).toEqual(['show_material', { ref: REF }])
			// The panel is an async component: its first import can take more than a few ticks under load.
			await vi.waitFor(() => expect(w.find('.tutor-panel').exists()).toBe(true))
			expect(w.find('.tutor-panel blockquote').text()).toBe('Shown excerpt')
		})

		it('an unknown ui_action type neither opens a panel nor navigates', async () => {
			const push = vi.fn()
			const w = await withCard({ $router: { push } })
			svc.callTool.mockResolvedValueOnce(shown({ type: 'run_js', label: 'x', target: {} }))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(w.find('.tutor-panel').exists()).toBe(false)
			expect(push).not.toHaveBeenCalled()
		})

		it('navigate pushes the mapped route and remembers the session', async () => {
			const push = vi.fn()
			const w = await withCard({ $router: { push } })
			expect(push).not.toHaveBeenCalled() // never without a server ui_action
			svc.callTool.mockResolvedValueOnce(shown({ type: 'navigate', view: 'course_leitner', params: { courseId: 4 }, label: 'Leitner' }))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(push).toHaveBeenCalledWith({ name: 'course-tab', params: { id: '4', tab: 'leitner' } })
			expect(tutorReturn.value).toEqual({ sessionId: 9 })
		})

		it('navigate to the tutor itself is ignored', async () => {
			const push = vi.fn()
			const w = await withCard({ $router: { push } })
			svc.callTool.mockResolvedValueOnce(shown({ type: 'navigate', view: 'tutor', params: { courseId: null }, label: 'Tutor' }))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(push).not.toHaveBeenCalled()
			expect(tutorReturn.value).toBeNull()
		})

		it('a failing suggest_material stays silent; 423 locks', async () => {
			svc.getState.mockResolvedValue(stateOk())
			let w = mountView()
			await flushPromises()
			svc.callTool.mockResolvedValueOnce(card()).mockRejectedValueOnce(errorOf(500, 'boom'))
			await startWalk(w)
			expect(w.text()).not.toContain('Something went wrong')
			expect(w.find('.tutor-chips').exists()).toBe(false)
			expect(w.text()).toContain('Q?')
			w.unmount()

			w = mountView()
			await flushPromises()
			svc.callTool.mockResolvedValueOnce(card()).mockRejectedValueOnce(errorOf(423, 'exam_active'))
			await startWalk(w)
			expect(w.text()).toContain('A graded exam is running')
		})

		it('show_material 404 shows a notice, drops the chip and does not refresh the card', async () => {
			const w = await withCard()
			svc.callTool.mockRejectedValueOnce(errorOf(404, 'unknown_ref'))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(w.text()).toContain('This material is no longer available.')
			expect(w.find('.tutor-chips__chip').exists()).toBe(false)
			expect(svc.getSession).not.toHaveBeenCalled()
		})

		it('show_material 409 does not refresh the card either', async () => {
			const w = await withCard()
			svc.callTool.mockRejectedValueOnce(errorOf(409, 'wrong_phase'))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(svc.getSession).not.toHaveBeenCalled()
		})

		it('resumes the open session after coming back from a tutor-opened view', async () => {
			setTutorReturn(12)
			svc.getState.mockResolvedValue(stateOk({ open_session: { id: 12, goal: {} } }))
			svc.getSession.mockResolvedValue({ session: { id: 12, phase: 'awaiting_answer', goal: {} }, progress: { cards: 1, first_try: 0, target_cards: 5 }, card: { questionId: 5, type: 'single', question: 'Back card', options: [{ key: 'A', text: 'one' }] } })
			svc.callTool.mockResolvedValue(suggest([]))
			const w = mountView()
			await flushPromises(); await flushPromises()
			expect(svc.getSession).toHaveBeenCalledWith(12)
			expect(w.text()).toContain('Back card')
			expect(tutorReturn.value).toBeNull()
		})

		it('without a tutor return the open session is not resumed automatically', async () => {
			svc.getState.mockResolvedValue(stateOk({ open_session: { id: 12, goal: {} } }))
			mountView()
			await flushPromises()
			expect(svc.getSession).not.toHaveBeenCalled()
		})

		const suggestCount = () => svc.callTool.mock.calls.filter((c) => c[2] === 'suggest_material').length

		it('asks for suggestions again after a checked answer', async () => {
			const w = await withCard()
			expect(suggestCount()).toBe(1)
			await w.find('.tutor-card__option').trigger('click')
			await buttonByText(w, 'Sure').trigger('click')
			svc.callTool.mockResolvedValueOnce({ name: 'check_answer', result: { correct: true, chosen: ['A'], correct_keys: ['A'], rating: 3 }, state: env('checked') }).mockResolvedValueOnce(suggest([]))
			svc.getSession.mockResolvedValueOnce({ session: { id: 9, phase: 'checked', goal: {} }, progress: { cards: 1, first_try: 1, target_cards: 5 }, card: { questionId: 5, type: 'single', question: 'Q?', options: [{ id: 1, key: 'A', text: 'one', is_correct: true }] } })
			await buttonByText(w, 'Check answer').trigger('click')
			await flushPromises()
			expect(suggestCount()).toBe(2)
			expect(w.find('.tutor-chips').exists()).toBe(false) // fresh (empty) suggestions replaced the old chips
		})

		it('asks for suggestions after a review answer and after a self-assessment', async () => {
			svc.getState.mockResolvedValue(stateOk())
			const w = mountView()
			await flushPromises()
			svc.callTool.mockResolvedValueOnce({ name: 'next_card', result: { card: { questionId: 7, type: 'open', question: 'Explain.', format: 'open_input' } }, state: env('open_input') }).mockResolvedValueOnce(suggest())
			await startWalk(w)
			expect(suggestCount()).toBe(1)
			svc.callTool.mockResolvedValueOnce({ name: 'check_answer', result: { needs_review: true, model_answer: 'M', explanation: null }, state: env('needs_review') }).mockResolvedValueOnce(suggest())
			await w.find('textarea').setValue('mine')
			await w.find('form.tutor-card__free').trigger('submit')
			await flushPromises()
			expect(suggestCount()).toBe(2)
			svc.selfAssess.mockResolvedValue({ result: { rating: 3 }, state: env('checked') })
			svc.callTool.mockResolvedValueOnce(suggest())
			await buttonByText(w, 'I had it').trigger('click')
			await flushPromises()
			expect(suggestCount()).toBe(3)
		})

		it('Close puts focus back on the chip that opened the panel', async () => {
			const w = await withCard()
			svc.callTool.mockResolvedValueOnce(shown(docAction))
			const chip = w.find('.tutor-chips__chip').element
			chip.focus()
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises(); await flushPromises()
			await vi.waitFor(() => expect(w.find('.tutor-panel__close').exists()).toBe(true))
			await w.find('.tutor-panel__close').trigger('click')
			await flushPromises()
			expect(w.find('.tutor-panel').exists()).toBe(false)
			expect(document.activeElement).toBe(chip)
		})

		it('a routed turn tool result with a ui_action opens the panel; an unknown one does not', async () => {
			const w = await withCard()
			svc.sendTurn.mockResolvedValueOnce({ reply: { text: 'Here.', source: 'template' }, routed_tool: { name: 'show_material', result: { ui_action: { type: 'run_js', label: 'x', target: {} } } }, state: env('awaiting_answer'), rag_sources: [] })
			await w.find('.tutor-composer textarea').setValue('show me')
			await w.find('form.tutor-composer').trigger('submit')
			await flushPromises()
			expect(w.find('.tutor-panel').exists()).toBe(false)
			svc.sendTurn.mockResolvedValueOnce({ reply: { text: 'Here.', source: 'template' }, routed_tool: { name: 'show_material', result: { ui_action: docAction } }, state: env('awaiting_answer'), rag_sources: [] })
			await w.find('.tutor-composer textarea').setValue('again')
			await w.find('form.tutor-composer').trigger('submit')
			await flushPromises(); await flushPromises()
			await vi.waitFor(() => expect(w.find('.tutor-panel blockquote').exists()).toBe(true))
			expect(w.find('.tutor-panel blockquote').text()).toBe('Shown excerpt')
		})

		it('a refused navigation does not leave a return button behind', async () => {
			const push = vi.fn().mockResolvedValue({ type: 4 })
			const w = await withCard({ $router: { push } })
			svc.callTool.mockResolvedValueOnce(shown({ type: 'navigate', view: 'skill_map', params: { courseId: null }, label: 'Skill map' }))
			await w.find('.tutor-chips__chip').trigger('click')
			await flushPromises()
			expect(push).toHaveBeenCalledWith({ name: 'skill-map' })
			expect(tutorReturn.value).toBeNull()
		})

		it('resuming after the return path asks for suggestions for the open card', async () => {
			setTutorReturn(12)
			svc.getState.mockResolvedValue(stateOk({ open_session: { id: 12, goal: {} } }))
			svc.getSession.mockResolvedValue({ session: { id: 12, phase: 'awaiting_answer', goal: {} }, progress: { cards: 1, first_try: 0, target_cards: 5 }, card: { questionId: 5, type: 'single', question: 'Back card', options: [{ key: 'A', text: 'one' }] } })
			svc.callTool.mockResolvedValue(suggest())
			const w = mountView()
			await flushPromises(); await flushPromises()
			expect(suggestCount()).toBe(1)
			expect(w.text()).toContain('Chapter 2')
		})
	})
})
