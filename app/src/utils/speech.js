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
 * Whether the browser can recognise `lang` on the device (Chrome >= 139,
 * SpeechRecognition.available with processLocally). Never downloads anything.
 * @returns {Promise<'unsupported'|'unavailable'|'downloadable'|'downloading'|'available'>}
 */
export async function getOnDeviceStatus(lang) {
	if (!isSttSupported()) {
		return 'unsupported'
	}
	const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition
	if (typeof Recognition.available !== 'function' || !('processLocally' in Recognition.prototype)) {
		return 'unsupported'
	}
	try {
		const status = await Recognition.available({ langs: [lang || 'de-DE'], processLocally: true })
		return ['unavailable', 'downloadable', 'downloading', 'available'].includes(status) ? status : 'unavailable'
	} catch (e) {
		return 'unsupported'
	}
}

/**
 * Downloads the on-device language pack. Only call from an explicit user action
 * (needs transient activation and may download a model); never called implicitly.
 * @returns {Promise<boolean>} true when the pack is installed
 */
export async function installOnDevice(lang) {
	if (!isSttSupported()) {
		return false
	}
	const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition
	if (typeof Recognition.install !== 'function') {
		return false
	}
	try {
		return !!(await Recognition.install({ langs: [lang || 'de-DE'], processLocally: true }))
	} catch (e) {
		return false
	}
}

/**
 * @param {{ lang?: string, onFinal?: Function, onError?: Function, onEnd?: Function, onModeChange?: Function }} options
 * onFinal(transcript) receives the recognised text (trimmed, may be empty).
 * On-device recognition is preferred automatically when the language pack is
 * already installed; `onDevice` (getter) is true only then, otherwise audio may
 * be sent to the browser vendor's servers. onModeChange(onDevice) fires when it
 * changes; `ready` resolves once the check is done. start() waits for a pending
 * check so audio never goes to the cloud by race.
 */
export function createRecognizer({ lang, onFinal, onError, onEnd, onModeChange } = {}) {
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

	let onDevice = false
	let check = null
	let currentLang = lang
	let readyPromise = Promise.resolve()
	let pendingStart = 0
	const setMode = (value) => {
		if (value !== onDevice) {
			onDevice = value
			onModeChange?.(onDevice)
		}
	}
	const refresh = (forLang) => {
		if (typeof Recognition.available !== 'function' || !('processLocally' in Recognition.prototype)) {
			readyPromise = Promise.resolve()
			return readyPromise
		}
		recognition.processLocally = false
		setMode(false)
		const mine = check = getOnDeviceStatus(forLang).then((status) => {
			if (check !== mine || forLang !== currentLang) {
				return
			}
			if (status === 'available') {
				recognition.processLocally = true
				setMode(true)
			}
		}).finally(() => {
			if (check === mine) {
				check = null
			}
		})
		readyPromise = mine
		return mine
	}
	refresh(lang)

	// A start() queued behind a pending check is cancelled by stop()/abort().
	// Nothing was started then, so no native `end` event will come: fire onEnd ourselves.
	const cancelPendingStart = () => {
		if (!pendingStart) {
			return false
		}
		pendingStart = 0
		onEnd?.()
		return true
	}

	return {
		// Always returns undefined. Without a pending check it starts synchronously
		// (and throws synchronously, as before); otherwise the start is deferred and
		// failures are reported through onError + onEnd.
		start: () => {
			if (!check) {
				recognition.start()
				return
			}
			const token = ++pendingStart
			check.then(() => {
				if (pendingStart !== token) {
					return
				}
				pendingStart = 0
				try {
					recognition.start()
				} catch (e) {
					onError?.({ error: 'start-failed', message: String(e?.message || e) })
					onEnd?.()
				}
			})
		},
		stop: () => {
			if (!cancelPendingStart()) {
				recognition.stop()
			}
		},
		abort: () => {
			if (!cancelPendingStart()) {
				recognition.abort()
			}
		},
		/** Re-checks only on a real language change; returns the check promise. */
		setLang: (next) => {
			if (next === currentLang) {
				return readyPromise
			}
			currentLang = next
			recognition.lang = next
			return refresh(next)
		},
		get onDevice() { return onDevice },
		/** Promise of the latest on-device check (updated by setLang/refreshOnDevice). */
		get ready() { return readyPromise },
		/** Re-check after an explicit installOnDevice() */
		refreshOnDevice: () => refresh(currentLang),
	}
}
