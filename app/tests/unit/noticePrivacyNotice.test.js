/**
 * Course type "notice": the privacy text learners see on a notice was the one of the mandatory
 * training. It said only completion status, completion time and opened versions are stored, and
 * talked about video playback. A notice stores more: the assignment periods (with the name as
 * shown and the reason for leaving), the deadlines, the reminders. The notice gets its own heading,
 * its own data list with how long each is kept, no video sentence, and its own "seen" key, so a
 * learner who folded the training text still sees the notice's text once.
 * Rendered in English from the shipped catalogue, so the translation is checked as well.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'anna' }) }))
vi.mock('@nextcloud/l10n', async () => (await import('./support/l10nCatalog.js')).l10nMock())

const { setTestLanguage, translate } = await import('./support/l10nCatalog.js')
const TrainingPrivacyNotice = (await import('../../src/components/TrainingPrivacyNotice.vue')).default

let app = null
let host = null
beforeEach(() => {
	window.localStorage.clear()
})
afterEach(() => {
	app?.unmount()
	app = null
	host?.remove()
	host = null
	window.localStorage.clear()
})

async function render(props) {
	setTestLanguage('en')
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(TrainingPrivacyNotice, props) })
	app.config.globalProperties.t = translate
	app.mount(host)
	await nextTick()
	return host.textContent
}

const en = (source) => {
	const text = translate('learning', source)
	expect(text, 'translated: ' + source).not.toBe(source)
	return text
}

describe('notice: the privacy text says what a notice stores', () => {
	it('names assignment periods, deadlines, reminders and how long they are kept, without the video sentence', async () => {
		const text = await render({ collapsible: true, documentOpens: true, notice: true })
		expect(host.querySelector('[data-test="training-privacy-notice"]')).not.toBeNull()
		expect(text).toContain(en('Datenschutzhinweis zu diesem Aushang'))
		expect(text).not.toContain(en('Datenschutzhinweis zur Pflichtschulung'))
		expect(text).toContain(en('Gespeichert werden, seit wann und bis wann dir dieser Aushang zugewiesen ist (direkt oder über eine Gruppe, und warum die Zuweisung endete), dein Name, wie er bei der Zuweisung angezeigt wurde, je Dokument und Fassung deine Frist, wann du es geöffnet und wann du es bestätigt hast, und wann eine Erinnerung an dich verschickt wurde und ob sie zugestellt wurde.'))
		expect(host.querySelector('[data-test="training-privacy-retention"]')).not.toBeNull()
		expect(text).not.toContain(en('Wiedergabemuster (welche Sekunden, wie oft) werden NICHT dauerhaft gespeichert.'))
	})

	it('a normal mandatory training keeps its text', async () => {
		const text = await render({ collapsible: true, documentOpens: true })
		expect(host.querySelector('[data-test="training-privacy-notice"]')).toBeNull()
		expect(text).toContain(en('Datenschutzhinweis zur Pflichtschulung'))
	})

	it('is shown expanded to a learner who folded the training text before', async () => {
		window.localStorage.setItem('learning:training-privacy-seen:anna', '1')
		window.localStorage.setItem('learning:training-privacy-seen:anna:opens', '1')
		await render({ collapsible: true, documentOpens: true, notice: true })
		expect(host.querySelector('[data-test="training-privacy-toggle"]').getAttribute('aria-expanded')).toBe('true')
	})

	it('folds once the notice text itself was seen', async () => {
		window.localStorage.setItem('learning:training-privacy-seen:anna:notice', '1')
		await render({ collapsible: true, documentOpens: true, notice: true })
		expect(host.querySelector('[data-test="training-privacy-toggle"]').getAttribute('aria-expanded')).toBe('false')
	})
})
