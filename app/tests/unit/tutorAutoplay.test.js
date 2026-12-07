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
vi.mock('../../src/utils/speech.js', () => ({
	isTtsSupported: () => true,
	isSttSupported: () => false,
	createSpeaker: () => speaker,
	createRecognizer: () => null,
}))
vi.mock('../../src/components/AiConsentPrompt.vue', () => ({ default: { name: 'AiConsentPrompt', render: () => null } }))

import { mount, flush } from './helpers/mountLite.js'
import { createPinia, setActivePinia } from 'pinia'
import * as svc from '../../src/services/TutorService.js'
import { useVirtuProfStore } from '../../src/stores/virtuProfStore.js'
import TutorView from '../../src/components/tutor/TutorView.vue'

const voice = (tts) => ({ tts_enabled: tts, stt_enabled: false, voice_lang: 'de-DE' })
const stateOk = (tts) => ({ available: true, voice: voice(tts), gamification_enabled: false, courses: [{ id: 1, name: 'Course' }] })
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
})
