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

	describe('privacy note and on-device download', () => {
		const NOTE_CLOUD = 'Chrome sends the audio'
		const NOTE_LOCAL = 'runs on this device; the audio does not leave it'
		const withStatus = (status, install = vi.fn(async () => true)) => {
			let current = status
			class Rec extends FakeRecognition {
				static available = vi.fn(async () => current)
				static install = install
				get processLocally() { return this._pl }
				set processLocally(v) { this._pl = v }
			}
			window.SpeechRecognition = Rec
			return { setStatus: (s) => { current = s }, install }
		}
		const installButton = (w) => w.findAll('button').find((b) => b.text().includes('Download speech recognition for offline use'))

		it('keeps the cloud note and offers no download when on-device is unsupported', async () => {
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			expect(w.text()).toContain(NOTE_CLOUD)
			expect(w.text()).not.toContain(NOTE_LOCAL)
			expect(installButton(w)).toBeUndefined()
		})

		it('says the audio stays on the device when the pack is installed', async () => {
			withStatus('available')
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			await flush()
			expect(w.text()).toContain(NOTE_LOCAL)
			expect(w.text()).not.toContain(NOTE_CLOUD)
			expect(installButton(w)).toBeUndefined()
		})

		it('offers an explicit download when downloadable, installs, then switches the note', async () => {
			const ctl = withStatus('downloadable')
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			await flush()
			expect(w.text()).toContain(NOTE_CLOUD)
			expect(ctl.install).not.toHaveBeenCalled()
			const button = installButton(w)
			expect(button).toBeDefined()
			ctl.setStatus('available')
			await button.trigger('click')
			await flush()
			await flush()
			expect(ctl.install).toHaveBeenCalledWith({ langs: ['en-US'], processLocally: true })
			expect(w.text()).toContain(NOTE_LOCAL)
			expect(installButton(w)).toBeUndefined()
		})

		it('shows a status when the download reports failure and re-enables the button', async () => {
			withStatus('downloadable', vi.fn(async () => false))
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			await flush()
			await installButton(w).trigger('click')
			await flush()
			await flush()
			expect(w.text()).toContain('Download failed')
			expect(installButton(w).attributes('disabled')).toBeUndefined()
		})

		it('does not leave an unhandled rejection when the install throws', async () => {
			withStatus('downloadable', vi.fn(async () => { throw new Error('refused') }))
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			await flush()
			await installButton(w).trigger('click')
			await flush()
			await flush()
			expect(w.text()).toContain('Download failed')
			expect(installButton(w).attributes('disabled')).toBeUndefined()
		})

		it('shows progress text while Chrome reports downloading', async () => {
			withStatus('downloading')
			const w = mount(TutorPushToTalk, { props: { lang: 'en-US' } })
			await flush()
			await flush()
			expect(w.text()).toContain('Downloading speech recognition')
			expect(installButton(w)).toBeUndefined()
		})
	})
	it('a plain click (screen reader) starts on the first and sends on the second; a pointer hold does not double-toggle', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		const button = w.find('button')
		button.element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(1)
		expect(w.emitted('listen-start')).toHaveLength(1)
		button.element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))
		await flush()
		expect(recognition.stop).toHaveBeenCalledTimes(1)
		recognition.onend()
		await flush()
		expect(w.emitted('listen-end')).toHaveLength(1)
		// pointer hold: the click that follows the release must not toggle again
		button.element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		button.element.dispatchEvent(new Event('pointerup', { bubbles: true }))
		button.element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(2)
		expect(recognition.stop).toHaveBeenCalledTimes(2)
	})
	it('a touch press (pointerdown, pointerup, pointerleave, click) does not reopen the microphone', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		const el = w.find('button').element
		el.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		el.dispatchEvent(new Event('pointerup', { bubbles: true }))
		el.dispatchEvent(new Event('pointerleave'))
		el.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))
		await flush()
		expect(recognition.start).toHaveBeenCalledTimes(1)
	})

	it('unmounting while the microphone is open tells the parent it closed', async () => {
		const w = mount(TutorPushToTalk)
		await flush()
		w.find('button').element.dispatchEvent(new Event('pointerdown', { bubbles: true, cancelable: true }))
		await flush()
		expect(w.emitted('listen-start')).toHaveLength(1)
		w.unmount()
		expect(w.emitted('listen-end')).toHaveLength(1)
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
