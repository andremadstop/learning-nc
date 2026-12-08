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
const speaker = vi.hoisted(() => ({ speak: vi.fn(), cancel: vi.fn(), speaking: vi.fn(() => true) }))
const rec = vi.hoisted(() => ({ opts: null }))
vi.mock('../../src/utils/speech.js', () => ({
	isTtsSupported: () => true,
	isSttSupported: () => true,
	createSpeaker: () => speaker,
	createRecognizer: (o) => (rec.opts = o, { start: vi.fn(), stop: vi.fn(), abort: vi.fn(), setLang: vi.fn(), ready: Promise.resolve(), onDevice: false, refreshOnDevice: vi.fn() }),
	getOnDeviceStatus: async () => 'unsupported',
	installOnDevice: async () => false,
}))
vi.mock('../../src/components/AiConsentPrompt.vue', () => ({ default: { name: 'AiConsentPrompt', render: () => null } }))

import { mount, flush } from './helpers/mountLite.js'
import { createPinia, setActivePinia } from 'pinia'
import * as svc from '../../src/services/TutorService.js'
import { useVirtuProfStore } from '../../src/stores/virtuProfStore.js'
import TutorView from '../../src/components/tutor/TutorView.vue'

const voice = (tts, stt = false) => ({ tts_enabled: tts, stt_enabled: stt, voice_lang: 'de-DE' })
const stateOk = (tts, stt = false) => ({ available: true, voice: voice(tts, stt), gamification_enabled: false, courses: [{ id: 1, name: 'Course' }] })
const env = { phase: 'awaiting_answer', hints_left: 3, progress: { cards: 0, first_try: 0, target_cards: 5 } }
const buttonByText = (w, text) => w.findAll('button').find((b) => b.text().includes(text))

async function startWalk(w) {
	svc.startSession.mockResolvedValue({ session: { id: 9, phase: 'idle', goal: { target_cards: 5, minutes: 20, due: 2 } } })
	svc.callTool.mockResolvedValueOnce({
		name: 'next_card', result: { card: { questionId: 5, type: 'single', question: 'Why **is** it?', format: 'awaiting_answer', options: [{ key: 'A', text: 'one' }, { key: 'B', text: 'two' }] } }, state: env,
	})
	await buttonByText(w, 'Start').trigger('click')
	await flush()
}

async function ask(w, text) {
	await w.find('.tutor-composer textarea').setValue(text)
	await w.find('form.tutor-composer').trigger('submit')
	await flush()
}

describe('tutor automatic read-aloud', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		Object.values(svc).filter((f) => typeof f === 'function' && 'mockReset' in f).forEach((f) => f.mockReset())
		speaker.speak.mockClear()
		speaker.cancel.mockClear()
	})

	it('reads each tutor answer exactly once, markdown stripped, in the voice language', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		// the card itself: question and options as their own segment
		expect(speaker.speak).toHaveBeenCalledTimes(1)
		expect(speaker.speak.mock.calls[0][0]).toEqual([{ text: 'Why is it?. A. one. B. two', lang: 'de-DE' }])
		speaker.speak.mockClear()

		svc.sendTurn.mockResolvedValue({ reply: { text: 'Think of **layers**: see `OSI`.' }, state: env })
		await ask(w, 'Help me')
		expect(speaker.speak).toHaveBeenCalledTimes(1)
		expect(speaker.speak.mock.calls[0][0]).toEqual([{ text: 'Think of layers: see OSI.', lang: 'de-DE' }])

		// an unrelated re-render does not read it again
		await w.setProps({})
		await flush()
		expect(speaker.speak).toHaveBeenCalledTimes(1)
	})

	it('a reply and a new card from the same update are spoken in one call, reply first', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speak.mockClear()
		svc.sendTurn.mockResolvedValue({
			reply: { text: 'Good, here is the next one.' },
			routed_tool: { name: 'next_card', result: { card: { questionId: 6, lang: 'en-GB', question: 'Next?', options: [{ key: 'A', text: 'x' }] } } },
			state: env,
		})
		await ask(w, 'next please')
		expect(speaker.speak).toHaveBeenCalledTimes(1)
		expect(speaker.speak.mock.calls[0][0]).toEqual([
			{ text: 'Good, here is the next one.', lang: 'de-DE' },
			{ text: 'Next?. A. x', lang: 'en-GB' },
		])
	})

	it('never speaks when tts_enabled is false', async () => {
		svc.getState.mockResolvedValue(stateOk(false))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		svc.sendTurn.mockResolvedValue({ reply: { text: 'An answer.' }, state: env })
		await ask(w, 'Help me')
		expect(w.text()).toContain('An answer.')
		expect(speaker.speak).not.toHaveBeenCalled()
	})

	it('Esc and the Stop button cancel the speech', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		expect(buttonByText(w, 'Stop')).toBeDefined()
		await buttonByText(w, 'Stop').trigger('click')
		expect(speaker.cancel).toHaveBeenCalledTimes(1)
		w.find('.tutor-view').element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
		await flush()
		expect(speaker.cancel).toHaveBeenCalledTimes(2)
	})

	it('cancels the speech when leaving the view', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.cancel.mockClear()
		w.unmount()
		expect(speaker.cancel).toHaveBeenCalled()
	})

	it('reloads the voice block when the voice settings change', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speak.mockClear()
		svc.getState.mockResolvedValue(stateOk(false))
		useVirtuProfStore().voiceSettingsVersion += 1
		await flush()
		expect(svc.getState).toHaveBeenCalledTimes(2)
		svc.sendTurn.mockResolvedValue({ reply: { text: 'Silent now.' }, state: env })
		await ask(w, 'Again')
		expect(speaker.speak).not.toHaveBeenCalled()
	})

	// Stands in for any card change that lands in a later tick than the reply (resume, a routed
	// next_card set after an await); the card id differs so the card watcher fires.
	it('a card that arrives after the reply (later await) waits and does not cut the reply off', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speak.mockClear()
		speaker.cancel.mockClear()
		speaker.speaking.mockReturnValue(true)
		svc.sendTurn.mockResolvedValue({
			reply: { text: 'Here is the explanation.' },
			routed_tool: { name: 'check_answer', result: { correct: true, chosen: ['A'] } },
			state: env,
		})
		svc.getSession.mockImplementation(() => new Promise((resolve) => setTimeout(() => resolve({
			session: { id: 9, phase: 'checked' }, progress: env.progress,
			card: { questionId: 7, type: 'single', question: 'Later?', options: [{ key: 'A', text: 'x' }] },
		}), 20)))
		await ask(w, 'check it')
		await new Promise((r) => setTimeout(r, 60))
		await flush()
		// only the reply was handed to the speaker so far; the card is queued behind it
		expect(speaker.speak).toHaveBeenCalledTimes(1)
		expect(speaker.speak.mock.calls[0][0]).toEqual([{ text: 'Here is the explanation.', lang: 'de-DE' }])
		// once the reply is finished the card is read
		speaker.speaking.mockReturnValue(false)
		await new Promise((r) => setTimeout(r, 400))
		expect(speaker.speak).toHaveBeenCalledTimes(2)
		expect(speaker.speak.mock.calls[1][0]).toEqual([{ text: 'Later?. A. x', lang: 'de-DE' }])
		speaker.speaking.mockReturnValue(true)
	})

	it('a new user turn (barge-in) interrupts what is being read and drops the queued rest', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speaking.mockReturnValue(true)
		speaker.cancel.mockClear()
		svc.sendTurn.mockResolvedValue({ reply: { text: 'Answer.' }, state: env })
		await ask(w, 'question')
		expect(speaker.cancel).toHaveBeenCalled()
	})

	it('a new user turn drops a card read that was queued behind the reply', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speak.mockClear()
		speaker.speaking.mockReturnValue(true)
		svc.sendTurn.mockResolvedValueOnce({
			reply: { text: 'Here is the explanation.' },
			routed_tool: { name: 'check_answer', result: { correct: true, chosen: ['A'] } },
			state: env,
		})
		svc.getSession.mockImplementation(() => new Promise((resolve) => setTimeout(() => resolve({
			session: { id: 9, phase: 'checked' }, progress: env.progress,
			card: { questionId: 7, type: 'single', question: 'Later?', options: [{ key: 'A', text: 'x' }] },
		}), 20)))
		await ask(w, 'check it')
		await new Promise((r) => setTimeout(r, 60))
		await flush()
		// the stale card read is queued; the learner now speaks again before the poll fires
		svc.sendTurn.mockResolvedValueOnce({ reply: { text: 'Fresh.' }, state: env })
		await ask(w, 'another')
		speaker.speaking.mockReturnValue(false)
		await new Promise((r) => setTimeout(r, 400))
		const spoken = speaker.speak.mock.calls.map((c) => JSON.stringify(c[0])).join('|')
		expect(spoken).not.toContain('Later?')
		speaker.speaking.mockReturnValue(true)
	})

	it('an open microphone stops the reading and keeps a deferred card text and later replies silent', async () => {
		vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
		try {
			svc.getState.mockResolvedValue(stateOk(true, true))
			const w = mount(TutorView)
			await flush()
			await startWalk(w)
			speaker.speak.mockClear()
			speaker.cancel.mockClear()
			const ptt = w.find('.tutor-ptt__button').element
			ptt.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
			await flush()
			expect(speaker.cancel).toHaveBeenCalled()
			// a reply that arrives while the learner still holds the button is not read into the microphone
			svc.sendTurn.mockResolvedValue({ reply: { text: 'Late answer.' }, state: env })
			await ask(w, 'typed question')
			vi.advanceTimersByTime(900)
			expect(speaker.speak).not.toHaveBeenCalled()
			ptt.dispatchEvent(new Event('pointerup', { bubbles: true }))
		} finally {
			vi.useRealTimers()
		}
	})

	it('a graded exam starting while the tutor reads stops the reading', async () => {
		svc.getState.mockResolvedValue(stateOk(true))
		const store = useVirtuProfStore()
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.cancel.mockClear()
		store.examMode = true
		await flush()
		expect(speaker.cancel).toHaveBeenCalled()
	})

	it('keeps every message spoken during a request, in order', async () => {
		svc.getState.mockResolvedValue(stateOk(false, true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		let release
		svc.sendTurn.mockImplementationOnce(() => new Promise((r) => { release = () => r({ reply: { text: 'first' }, state: env }) }))
		svc.sendTurn.mockResolvedValue({ reply: { text: 'later' }, state: env })
		await ask(w, 'one')
		rec.opts.onFinal('two')
		rec.opts.onFinal('three')
		release()
		await flush()
		await flush()
		expect(svc.sendTurn.mock.calls.map((c) => c[1].message)).toEqual(['one', 'two', 'three'])
	})

	it('says so when a spoken message can no longer be sent', async () => {
		svc.getState.mockResolvedValue(stateOk(false, true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		let release
		svc.sendTurn.mockImplementationOnce(() => new Promise((r) => {
			release = () => r({ reply: { text: 'done' }, routed_tool: { name: 'next_card', result: { card: null }, state: env }, state: env })
		}))
		await ask(w, 'one')
		rec.opts.onFinal('two')
		release()
		await flush()
		await flush()
		expect(svc.sendTurn).toHaveBeenCalledTimes(1)
		expect(w.text()).toContain('Your message was not sent: two')
	})

	it('a deferred card read does not start once the microphone opened', async () => {
		svc.getState.mockResolvedValue(stateOk(true, true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		speaker.speak.mockClear()
		speaker.speaking.mockReturnValue(true)
		svc.sendTurn.mockResolvedValueOnce({
			reply: { text: 'Here is the explanation.' },
			routed_tool: { name: 'check_answer', result: { correct: true, chosen: ['A'] } },
			state: env,
		})
		svc.getSession.mockImplementation(() => new Promise((resolve) => setTimeout(() => resolve({
			session: { id: 9, phase: 'checked' }, progress: env.progress,
			card: { questionId: 7, type: 'single', question: 'Deferred?', options: [{ key: 'A', text: 'x' }] },
		}), 20)))
		await ask(w, 'check it')
		await new Promise((r) => setTimeout(r, 60))
		await flush()
		w.find('.tutor-ptt__button').element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		speaker.speaking.mockReturnValue(false)
		await new Promise((r) => setTimeout(r, 400))
		const spoken = speaker.speak.mock.calls.map((c) => JSON.stringify(c[0])).join('|')
		expect(spoken).not.toContain('Deferred?')
		speaker.speaking.mockReturnValue(true)
	})

	it('shows the unsent text unescaped (apostrophes stay apostrophes)', async () => {
		svc.getState.mockResolvedValue(stateOk(false, true))
		const w = mount(TutorView)
		await flush()
		await startWalk(w)
		let release
		svc.sendTurn.mockImplementationOnce(() => new Promise((r) => {
			release = () => r({ reply: { text: 'done' }, routed_tool: { name: 'next_card', result: { card: null }, state: env }, state: env })
		}))
		await ask(w, 'one')
		rec.opts.onFinal("Can't you explain & <b>")
		release()
		await flush()
		await flush()
		expect(w.text()).toContain("Your message was not sent: Can't you explain & <b>")
	})
})
