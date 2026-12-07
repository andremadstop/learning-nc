/**
 * Browser speech helpers (Web Speech API): text-to-speech and speech recognition.
 * Extracted from VirtuProfBubble so the tutor can share the same behaviour.
 */

const VOICES_WAIT_MS = 1000
const SPEECH_RATE = 0.95

export function isTtsSupported() {
	return typeof window !== 'undefined' && 'speechSynthesis' in window
}

export function isSttSupported() {
	return typeof window !== 'undefined' && !!(window.SpeechRecognition || window.webkitSpeechRecognition)
}

function pickVoice(voices, lang) {
	const preferredLang = String(lang || '').split('-')[0].toLowerCase()
	return voices.find((voice) => {
		const voiceLang = String(voice.lang || '').toLowerCase()
		return voiceLang.startsWith(preferredLang) && String(voice.name || '').includes('Google')
	}) || voices.find((voice) => String(voice.lang || '').toLowerCase().startsWith(preferredLang))
}

/**
 * @param {{ lang?: string }} [options] default language for segments without their own `lang`
 */
export function createSpeaker({ lang } = {}) {
	let generation = 0
	let pending = 0
	let voicesReady = null

	function waitForVoices() {
		const synth = window.speechSynthesis
		if (voicesReady) {
			return voicesReady
		}
		if (synth.getVoices().length > 0) {
			voicesReady = Promise.resolve()
			return voicesReady
		}
		voicesReady = new Promise((resolve) => {
			let timer = null
			const done = () => {
				clearTimeout(timer)
				synth.removeEventListener?.('voiceschanged', done)
				resolve()
			}
			synth.addEventListener?.('voiceschanged', done)
			timer = setTimeout(done, VOICES_WAIT_MS)
		})
		return voicesReady
	}

	return {
		/**
		 * @param {Array<{text: string, lang?: string}>} segments spoken in order
		 */
		async speak(segments) {
			if (!isTtsSupported() || !window.speechSynthesis) {
				return
			}
			const parts = (Array.isArray(segments) ? segments : [])
				.map((segment) => ({
					text: String(segment?.text || '').trim(),
					lang: segment?.lang || lang || (typeof navigator !== 'undefined' && navigator.language) || 'de-DE',
				}))
				.filter((segment) => segment.text)
			if (parts.length === 0) {
				return
			}

			const synth = window.speechSynthesis
			synth.cancel()
			const mine = ++generation
			pending += parts.length

			await waitForVoices()
			if (mine !== generation) {
				return
			}

			const voices = synth.getVoices()
			const settle = () => { pending = Math.max(0, pending - 1) }
			for (const part of parts) {
				const utterance = new window.SpeechSynthesisUtterance(part.text)
				utterance.lang = part.lang
				utterance.rate = SPEECH_RATE
				utterance.pitch = 1
				const voice = pickVoice(voices, part.lang)
				if (voice) {
					utterance.voice = voice
				}
				utterance.onend = settle
				utterance.onerror = settle
				synth.speak(utterance)
			}
		},
		cancel() {
			generation++
			pending = 0
			if (isTtsSupported() && window.speechSynthesis) {
				window.speechSynthesis.cancel()
			}
		},
		speaking() {
			return pending > 0 || !!(isTtsSupported() && window.speechSynthesis?.speaking)
		},
	}
}

/**
 * @param {{ lang?: string, onFinal?: Function, onError?: Function, onEnd?: Function }} options
 * onFinal(transcript) receives the recognised text (trimmed, may be empty).
 */
export function createRecognizer({ lang, onFinal, onError, onEnd } = {}) {
	if (!isSttSupported()) {
		return null
	}
	const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition
	const recognition = new Recognition()
	recognition.lang = lang
	recognition.interimResults = false
	recognition.maxAlternatives = 1
	recognition.onresult = (event) => {
		const transcript = String(event?.results?.[0]?.[0]?.transcript || '').trim()
		onFinal?.(transcript)
	}
	recognition.onerror = (event) => {
		onError?.(event)
	}
	recognition.onend = () => {
		onEnd?.()
	}
	return {
		start: () => recognition.start(),
		stop: () => recognition.stop(),
		abort: () => recognition.abort(),
		setLang: (next) => { recognition.lang = next },
	}
}
