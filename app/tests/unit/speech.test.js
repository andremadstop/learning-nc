import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createRecognizer, createSpeaker, getOnDeviceStatus, installOnDevice, isSttSupported, isTtsSupported } from '../../src/utils/speech.js'

function makeSynth(initialVoices = []) {
	const listeners = {}
	const synth = {
		voices: initialVoices,
		speaking: false,
		spoken: [],
		cancel: vi.fn(),
		speak: vi.fn((u) => synth.spoken.push(u)),
		getVoices: () => synth.voices,
		addEventListener: (name, fn) => { (listeners[name] ||= []).push(fn) },
		removeEventListener: (name, fn) => { listeners[name] = (listeners[name] || []).filter((f) => f !== fn) },
		emit: (name) => (listeners[name] || []).slice().forEach((fn) => fn()),
	}
	return synth
}

class FakeUtterance {
	constructor(text) { this.text = text }
}

class FakeRecognition {
	constructor() {
		FakeRecognition.last = this
		this.start = vi.fn()
		this.stop = vi.fn()
		this.abort = vi.fn()
	}
}

const orig = {}
beforeEach(() => {
	orig.synth = window.speechSynthesis
	orig.utt = window.SpeechSynthesisUtterance
	orig.sr = window.SpeechRecognition
	orig.wsr = window.webkitSpeechRecognition
	window.SpeechSynthesisUtterance = FakeUtterance
})
afterEach(() => {
	vi.useRealTimers()
	window.speechSynthesis = orig.synth
	window.SpeechSynthesisUtterance = orig.utt
	window.SpeechRecognition = orig.sr
	window.webkitSpeechRecognition = orig.wsr
	if (orig.synth === undefined) delete window.speechSynthesis
	if (orig.sr === undefined) delete window.SpeechRecognition
	if (orig.wsr === undefined) delete window.webkitSpeechRecognition
})

describe('support checks', () => {
	it('detect the APIs', () => {
		window.speechSynthesis = makeSynth()
		delete window.SpeechRecognition
		delete window.webkitSpeechRecognition
		expect(isTtsSupported()).toBe(true)
		expect(isSttSupported()).toBe(false)
		window.webkitSpeechRecognition = FakeRecognition
		expect(isSttSupported()).toBe(true)
	})
})

describe('createSpeaker', () => {
	it('speaks at once when voices are already loaded, rate 0.95, prefers Google voices', async () => {
		const synth = makeSynth([
			{ name: 'Plain', lang: 'de-DE' },
			{ name: 'Google Deutsch', lang: 'de-DE' },
		])
		window.speechSynthesis = synth
		await createSpeaker({ lang: 'de-DE' }).speak([{ text: ' Hallo ', lang: 'de-DE' }])
		expect(synth.cancel).toHaveBeenCalled()
		expect(synth.spoken).toHaveLength(1)
		expect(synth.spoken[0].text).toBe('Hallo')
		expect(synth.spoken[0].rate).toBe(0.95)
		expect(synth.spoken[0].voice.name).toBe('Google Deutsch')
	})

	it('falls back to any voice of the language', async () => {
		const synth = makeSynth([{ name: 'Plain', lang: 'en-GB' }])
		window.speechSynthesis = synth
		await createSpeaker().speak([{ text: 'Hi', lang: 'en-US' }])
		expect(synth.spoken[0].voice.name).toBe('Plain')
	})

	it('waits for voiceschanged and resolves on the event', async () => {
		const synth = makeSynth([])
		window.speechSynthesis = synth
		const p = createSpeaker({ lang: 'de-DE' }).speak([{ text: 'Hallo', lang: 'de-DE' }])
		await Promise.resolve()
		expect(synth.speak).not.toHaveBeenCalled()
		synth.voices = [{ name: 'Google Deutsch', lang: 'de-DE' }]
		synth.emit('voiceschanged')
		await p
		expect(synth.spoken[0].voice.name).toBe('Google Deutsch')
	})

	it('stops waiting after 1 s without the event', async () => {
		vi.useFakeTimers()
		const synth = makeSynth([])
		window.speechSynthesis = synth
		const p = createSpeaker().speak([{ text: 'Hallo', lang: 'de-DE' }])
		await vi.advanceTimersByTimeAsync(999)
		expect(synth.speak).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(2)
		await p
		expect(synth.spoken).toHaveLength(1)
		expect(synth.spoken[0].voice).toBeUndefined()
	})

	it('waits only on first use', async () => {
		vi.useFakeTimers()
		const synth = makeSynth([])
		window.speechSynthesis = synth
		const speaker = createSpeaker()
		const p = speaker.speak([{ text: 'a', lang: 'de-DE' }])
		await vi.advanceTimersByTimeAsync(1000)
		await p
		await speaker.speak([{ text: 'b', lang: 'de-DE' }])
		expect(synth.spoken.map((u) => u.text)).toEqual(['a', 'b'])
	})

	it('speaks each segment with its own language, skipping empty ones', async () => {
		const synth = makeSynth([{ name: 'x', lang: 'de-DE' }, { name: 'y', lang: 'en-US' }])
		window.speechSynthesis = synth
		await createSpeaker({ lang: 'de-DE' }).speak([
			{ text: 'Antwort', lang: 'de-DE' },
			{ text: '  ', lang: 'de-DE' },
			{ text: 'What is DNS?', lang: 'en-US' },
			{ text: 'Default lang' },
		])
		expect(synth.spoken.map((u) => [u.text, u.lang])).toEqual([
			['Antwort', 'de-DE'],
			['What is DNS?', 'en-US'],
			['Default lang', 'de-DE'],
		])
		expect(synth.spoken[1].voice.name).toBe('y')
	})

	it('cancel() cancels the synthesis and drops a speak still waiting for voices', async () => {
		const synth = makeSynth([])
		window.speechSynthesis = synth
		const speaker = createSpeaker()
		const p = speaker.speak([{ text: 'Hallo', lang: 'de-DE' }])
		expect(speaker.speaking()).toBe(true)
		synth.cancel.mockClear()
		speaker.cancel()
		expect(synth.cancel).toHaveBeenCalledTimes(1)
		expect(speaker.speaking()).toBe(false)
		synth.emit('voiceschanged')
		await p
		expect(synth.speak).not.toHaveBeenCalled()
	})

	it('speaking() follows the utterances', async () => {
		const synth = makeSynth([{ name: 'x', lang: 'de-DE' }])
		window.speechSynthesis = synth
		const speaker = createSpeaker()
		await speaker.speak([{ text: 'a', lang: 'de-DE' }])
		expect(speaker.speaking()).toBe(true)
		synth.spoken[0].onend()
		expect(speaker.speaking()).toBe(false)
		synth.speaking = true
		expect(speaker.speaking()).toBe(true)
	})

	it('does nothing without speechSynthesis', async () => {
		delete window.speechSynthesis
		const speaker = createSpeaker()
		await expect(speaker.speak([{ text: 'a', lang: 'de-DE' }])).resolves.toBeUndefined()
		expect(() => speaker.cancel()).not.toThrow()
		expect(speaker.speaking()).toBe(false)
	})
})

describe('createRecognizer', () => {
	it('returns null without the API', () => {
		delete window.SpeechRecognition
		delete window.webkitSpeechRecognition
		expect(createRecognizer({ lang: 'de-DE' })).toBeNull()
	})

	it('sets options, forwards start/stop/abort and callbacks', () => {
		window.webkitSpeechRecognition = FakeRecognition
		const onFinal = vi.fn()
		const onError = vi.fn()
		const onEnd = vi.fn()
		const rec = createRecognizer({ lang: 'fr-FR', onFinal, onError, onEnd })
		const raw = FakeRecognition.last
		expect(raw.lang).toBe('fr-FR')
		expect(raw.interimResults).toBe(false)
		expect(raw.maxAlternatives).toBe(1)
		rec.start(); rec.stop(); rec.abort()
		expect(raw.start).toHaveBeenCalled()
		expect(raw.stop).toHaveBeenCalled()
		expect(raw.abort).toHaveBeenCalled()
		raw.onresult({ results: [[{ transcript: ' bonjour ' }]] })
		expect(onFinal).toHaveBeenCalledWith('bonjour')
		raw.onresult({ results: [] })
		expect(onFinal).toHaveBeenLastCalledWith('')
		const err = { error: 'no-speech' }
		raw.onerror(err)
		expect(onError).toHaveBeenCalledWith(err)
		raw.onend()
		expect(onEnd).toHaveBeenCalled()
		rec.setLang('en-US')
		expect(raw.lang).toBe('en-US')
	})

	it('works without callbacks and prefers the unprefixed constructor', () => {
		window.SpeechRecognition = FakeRecognition
		const rec = createRecognizer({ lang: 'de-DE' })
		const raw = FakeRecognition.last
		expect(() => { raw.onresult({}); raw.onerror({}); raw.onend() }).not.toThrow()
		expect(rec).not.toBeNull()
	})
})

describe('on-device recognition', () => {
	function makeLocalRecognition(status) {
		class Rec extends FakeRecognition {
			constructor() { super(); this.processLocally = false }
		}
		Rec.prototype.processLocally = false
		Rec.available = vi.fn(async () => status)
		Rec.install = vi.fn(async () => true)
		return Rec
	}

	it('sets processLocally and onDevice when the pack is available', async () => {
		const Rec = makeLocalRecognition('available')
		window.SpeechRecognition = Rec
		const onModeChange = vi.fn()
		const rec = createRecognizer({ lang: 'de-DE', onModeChange })
		expect(rec.onDevice).toBe(false)
		await rec.ready
		expect(Rec.available).toHaveBeenCalledWith({ langs: ['de-DE'], processLocally: true })
		expect(FakeRecognition.last.processLocally).toBe(true)
		expect(rec.onDevice).toBe(true)
		expect(onModeChange).toHaveBeenCalledWith(true)
		expect(Rec.install).not.toHaveBeenCalled()
	})

	it('start waits for the pending check so audio is not sent out by race', async () => {
		window.SpeechRecognition = makeLocalRecognition('available')
		const rec = createRecognizer({ lang: 'de-DE' })
		expect(rec.start()).toBeUndefined()
		expect(FakeRecognition.last.start).not.toHaveBeenCalled()
		await rec.ready
		expect(FakeRecognition.last.start).toHaveBeenCalled()
		expect(FakeRecognition.last.processLocally).toBe(true)
	})

	it('stays remote and never downloads when the pack is only downloadable', async () => {
		const Rec = makeLocalRecognition('downloadable')
		window.SpeechRecognition = Rec
		const rec = createRecognizer({ lang: 'fr-FR' })
		await rec.ready
		expect(FakeRecognition.last.processLocally).toBe(false)
		expect(rec.onDevice).toBe(false)
		expect(Rec.install).not.toHaveBeenCalled()
		expect(await getOnDeviceStatus('fr-FR')).toBe('downloadable')
		expect(await installOnDevice('fr-FR')).toBe(true)
		expect(Rec.install).toHaveBeenCalledWith({ langs: ['fr-FR'], processLocally: true })
	})

	it('re-checks on setLang and drops local mode for an unavailable language', async () => {
		const Rec = makeLocalRecognition('available')
		window.SpeechRecognition = Rec
		const rec = createRecognizer({ lang: 'de-DE' })
		await rec.ready
		Rec.available.mockResolvedValue('unavailable')
		const recheck = rec.setLang('ru-RU')
		expect(rec.onDevice).toBe(false)
		expect(FakeRecognition.last.processLocally).toBe(false)
		expect(rec.ready).toBe(recheck)
		await rec.ready
		expect(Rec.available).toHaveBeenLastCalledWith({ langs: ['ru-RU'], processLocally: true })
		expect(rec.onDevice).toBe(false)
		expect(FakeRecognition.last.processLocally).toBe(false)
	})

	it('setLang with the same language does not re-check or flap the mode', async () => {
		const Rec = makeLocalRecognition('available')
		window.SpeechRecognition = Rec
		const onModeChange = vi.fn()
		const rec = createRecognizer({ lang: 'de-DE', onModeChange })
		await rec.ready
		onModeChange.mockClear()
		rec.setLang('de-DE')
		expect(Rec.available).toHaveBeenCalledTimes(1)
		expect(rec.onDevice).toBe(true)
		expect(onModeChange).not.toHaveBeenCalled()
		rec.start()
		expect(FakeRecognition.last.start).toHaveBeenCalledTimes(1)
	})

	it.each(['stop', 'abort'])('%s before the check resolves cancels the queued start', async (method) => {
		window.SpeechRecognition = makeLocalRecognition('available')
		const onEnd = vi.fn()
		const rec = createRecognizer({ lang: 'de-DE', onEnd })
		rec.start()
		rec[method]()
		await rec.ready
		await Promise.resolve()
		expect(FakeRecognition.last.start).not.toHaveBeenCalled()
		expect(FakeRecognition.last[method]).not.toHaveBeenCalled()
		expect(onEnd).toHaveBeenCalledTimes(1)
	})

	it('reports a failing deferred start via onError and onEnd without an unhandled rejection', async () => {
		window.SpeechRecognition = makeLocalRecognition('available')
		const onError = vi.fn()
		const onEnd = vi.fn()
		const rec = createRecognizer({ lang: 'de-DE', onError, onEnd })
		FakeRecognition.last.start.mockImplementation(() => { throw new Error('InvalidStateError') })
		const unhandled = vi.fn()
		process.on('unhandledRejection', unhandled)
		rec.start()
		await rec.ready
		await new Promise((r) => setTimeout(r, 0))
		process.off('unhandledRejection', unhandled)
		expect(unhandled).not.toHaveBeenCalled()
		expect(onError).toHaveBeenCalledWith(expect.objectContaining({ error: 'start-failed' }))
		expect(onEnd).toHaveBeenCalledTimes(1)
	})

	it('a rejecting available() falls back to remote and still starts', async () => {
		const Rec = makeLocalRecognition('available')
		Rec.available = vi.fn(async () => { throw new Error('blocked') })
		window.SpeechRecognition = Rec
		const rec = createRecognizer({ lang: 'de-DE' })
		rec.start()
		await rec.ready
		await Promise.resolve()
		expect(rec.onDevice).toBe(false)
		expect(FakeRecognition.last.processLocally).toBe(false)
		expect(FakeRecognition.last.start).toHaveBeenCalledTimes(1)
	})

	it('works unchanged without the on-device API', async () => {
		window.SpeechRecognition = FakeRecognition
		const rec = createRecognizer({ lang: 'de-DE' })
		await rec.ready
		expect(rec.onDevice).toBe(false)
		rec.start()
		expect(FakeRecognition.last.start).toHaveBeenCalled()
		expect(await getOnDeviceStatus('de-DE')).toBe('unsupported')
		expect(await installOnDevice('de-DE')).toBe(false)
	})
})
