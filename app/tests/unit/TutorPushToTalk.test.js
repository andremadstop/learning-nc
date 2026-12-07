import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text)
})
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text),
	translate: (app, text) => text,
	translatePlural: (app, s, p, c) => (c === 1 ? s : p),
	getLanguage: () => 'en',
	getCanonicalLocale: () => 'en-US',
	isRTL: () => false,
}))

import { mount, flush } from './helpers/mountLite.js'
import { createPinia, setActivePinia } from 'pinia'
import { useA11yStore } from '../../src/stores/a11yStore.js'
import TutorPushToTalk from '../../src/components/tutor/TutorPushToTalk.vue'
import TutorComposer from '../../src/components/tutor/TutorComposer.vue'

let recognition
class FakeRecognition {
	constructor() {
		recognition = this
		this.start = vi.fn()
		this.stop = vi.fn()
		this.abort = vi.fn()
	}
}

const speakerStub = () => ({ speak: vi.fn(), cancel: vi.fn(), speaking: vi.fn(() => false) })
const key = (el, type, k, extra = {}) => el.dispatchEvent(new KeyboardEvent(type, { key: k, bubbles: true, cancelable: true, ...extra }))
const result = (text) => recognition.onresult({ results: [[{ transcript: text }]] })

describe('TutorPushToTalk', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		window.SpeechRecognition = FakeRecognition
		recognition = null
	})
	afterEach(() => {
		delete window.SpeechRecognition
		document.body.innerHTML = ''
	})

	it('pointer hold starts, release stops and the recognised text is emitted', async () => {
		const w = mount(TutorPushToTalk, { props: { lang: 'de-DE' } })
		await flush()
		const button = w.find('button')
		expect(button.attributes('aria-pressed')).toBe('false')
		button.element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(1)
		expect(recognition.lang).toBe('de-DE')
		expect(button.attributes('aria-pressed')).toBe('true')
		expect(w.find('[role="status"].tutor-ptt__status').text()).toBe('Listening …')
		button.element.dispatchEvent(new Event('pointerup', { bubbles: true }))
		await flush()
		expect(recognition.stop).toHaveBeenCalledTimes(1)
		expect(button.attributes('aria-pressed')).toBe('false')
		result('what is a subnet')
		recognition.onend()
		await flush()
		expect(w.emitted('final')).toEqual([['what is a subnet']])
	})

	it('an empty result sends nothing and says so', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		const button = w.find('button')
		button.element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		button.element.dispatchEvent(new Event('pointerup', { bubbles: true }))
		result('')
		recognition.onend()
		await flush()
		expect(w.emitted('final')).toBeUndefined()
		expect(w.text()).toContain("Didn't catch that.")
	})

	it('pressing while the tutor speaks cancels the speech (barge-in)', async () => {
		const speaker = speakerStub()
		const w = mount(TutorPushToTalk, { props: { speaker, speaking: true } })
		await flush()
		expect(w.text()).toContain('Speaking …')
		w.find('button').element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		expect(speaker.cancel).toHaveBeenCalledTimes(1)
		expect(recognition.start).toHaveBeenCalledTimes(1)
	})

	it('Space hold and release works and key repeat is ignored; Enter too', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		const el = w.find('button').element
		key(el, 'keydown', ' ')
		key(el, 'keydown', ' ', { repeat: true })
		key(el, 'keydown', ' ', { repeat: true })
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(1)
		key(el, 'keyup', ' ')
		await flush()
		expect(recognition.stop).toHaveBeenCalledTimes(1)
		key(el, 'keydown', 'Enter')
		key(el, 'keyup', 'Enter')
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(2)
		key(el, 'keydown', 'a')
		expect(recognition.start).toHaveBeenCalledTimes(2)
	})

	it('is not locked while thinking or speaking', async () => {
		const w = mount(TutorPushToTalk, { props: { thinking: true, speaking: true } })
		await flush()
		expect(w.find('button').attributes('disabled')).toBeUndefined()
		expect(w.text()).toContain('Thinking …')
	})

	it('pulses only when motion is allowed', async () => {
		const a11y = useA11yStore()
		const w = mount(TutorPushToTalk)
		await flush()
		const el = w.find('button').element
		el.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		expect(el.classList.contains('tutor-ptt__button--pulse')).toBe(true)
		el.dispatchEvent(new Event('pointerup', { bubbles: true }))
		a11y.setEnabled(false)
		el.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		expect(el.classList.contains('tutor-ptt__button--pulse')).toBe(false)
		expect(el.getAttribute('aria-pressed')).toBe('true')
	})

	it('leaving the view cancels the speech and aborts the recognition', async () => {
		const speaker = speakerStub()
		const w = mount(TutorPushToTalk, { props: { speaker } })
		await flush()
		w.unmount()
		expect(speaker.cancel).toHaveBeenCalled()
		expect(recognition.abort).toHaveBeenCalled()
	})

	it('has a collapsible privacy note', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		expect(w.find('details').exists()).toBe(true)
		expect(w.find('details').text()).toContain('Chrome sends the audio')
	})
})

describe('TutorComposer voice', () => {
	beforeEach(() => { setActivePinia(createPinia()) })
	afterEach(() => {
		delete window.SpeechRecognition
		document.body.innerHTML = ''
	})

	it('without SpeechRecognition shows the note and keeps the text input', async () => {
		delete window.SpeechRecognition
		delete window.webkitSpeechRecognition
		const w = mount(TutorComposer, { props: { voice: { stt_enabled: true, tts_enabled: false, voice_lang: 'en-GB' } } })
		await flush()
		expect(w.text()).toContain('Speaking is not available in this browser. You can type instead.')
		expect(w.find('.tutor-ptt__button').exists()).toBe(false)
		await w.find('textarea').setValue('typed')
		await w.find('form').trigger('submit')
		expect(w.emitted('send')).toEqual([['typed']])
	})

	it('stays unlocked while busy and forwards spoken text', async () => {
		window.SpeechRecognition = FakeRecognition
		const w = mount(TutorComposer, { props: { disabled: true, busy: true, voice: { stt_enabled: true, voice_lang: 'en-GB' } } })
		await flush()
		expect(w.find('textarea').attributes('disabled')).toBeDefined()
		const button = w.find('.tutor-ptt__button')
		expect(button.attributes('disabled')).toBeUndefined()
		button.element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		button.element.dispatchEvent(new Event('pointerup', { bubbles: true }))
		result('spoken question')
		await flush()
		expect(w.emitted('send')).toEqual([['spoken question']])
	})

	it('shows a Stop button while speaking', async () => {
		const w = mount(TutorComposer, { props: { speaking: true, voice: { tts_enabled: true } } })
		await flush()
		const stop = w.findAll('button').find((b) => b.text() === 'Stop')
		await stop.trigger('click')
		expect(w.emitted('stop')).toHaveLength(1)
		expect(w.text()).toContain('Speaking …')
	})

	it('shows no voice controls when both settings are off', async () => {
		const w = mount(TutorComposer, { props: { voice: {} } })
		await flush()
		expect(w.find('.tutor-composer__voice').exists()).toBe(false)
	})
})
