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
const mountView = () => mount(TutorView)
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
		expect(svc.callTool.mock.calls[0].slice(2)).toEqual(['next_card', {}])
		// recall: no options at all
		expect(w.find('.tutor-card__options').exists()).toBe(false)
		expect(w.text()).toContain('Answer in your own words')

		svc.callTool.mockResolvedValueOnce({
			name: 'check_answer', result: { stage: 'recall_noted', options: [{ key: 'A', text: 'one' }, { key: 'B', text: 'two' }] }, state: env('awaiting_answer'),
		})
		await w.find('textarea').setValue('my own idea')
		await w.find('form.tutor-card__free').trigger('submit')
		await flushPromises()
		expect(svc.callTool.mock.calls[1].slice(2)).toEqual(['check_answer', { answer: 'my own idea' }])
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
		expect(svc.callTool.mock.calls[2].slice(2)).toEqual(['check_answer', { answer: 'B', confidence: 'sure' }])
		expect(w.findAll('.tutor-card__option--correct')).toHaveLength(1)
		expect(buttonByText(w, 'I had it')).toBeUndefined()

		svc.callTool.mockResolvedValueOnce({
			name: 'next_card', result: { card: { questionId: 6, type: 'single', question: 'Next?', format: 'awaiting_answer', options: [{ key: 'A', text: 'x' }] } }, state: env('awaiting_answer'),
		})
		await buttonByText(w, 'Next card').trigger('click')
		await flushPromises()
		expect(svc.callTool.mock.calls[3].slice(2)).toEqual(['next_card', {}])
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
		const stage = w.find('.tutor-view__stage')
		expect(stage.exists()).toBe(true)
		expect(stage.element.classList.contains('tutor-view__stage--split')).toBe(true)
		expect(stage.find('.tutor-card').exists()).toBe(true)
		expect(stage.find('.tutor-transcript.tutor-view__side').exists()).toBe(true)
		expect(w.find('.tutor-view').element.classList.contains('tutor-view--wide')).toBe(true)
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
})
