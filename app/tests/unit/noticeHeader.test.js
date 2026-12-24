// @vitest-environment jsdom
/**
 * Course type "notice": the notice text is Markdown written by an instructor and shown to every
 * assignee. NoticeHeader must render it only through materialMarkdown.js (markdown-it without
 * HTML, then DOMPurify) — in the learners' view and in the instructors' preview. jsdom, not
 * happy-dom: DOMPurify needs a real DOM (happy-dom drops the first element).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url, p = {}) => url.replace(/\{(\w+)\}/g, (_, k) => String(p[k]))) }))
vi.mock('@nextcloud/l10n', () => ({
	translate: (app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), text),
	translatePlural: (app, s, p, count, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), count === 1 ? s : p).split('%n').join(String(count)),
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: { name: 'NcButton', props: ['disabled', 'variant', 'type'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' },
}))

import axios from '@nextcloud/axios'
import NoticeHeader from '../../src/components/NoticeHeader.vue'

const EVIL = [
	'# Hausordnung',
	'',
	'<script>window.pwned = 1</script>',
	'<img src=x onerror="window.pwned = 2">',
	'[Klick](javascript:window.pwned=3) und [gut](https://example.org)',
	'',
	'![bild](https://tracker.example/pixel.png)',
].join('\n')

let app = null
let host = null

/** Every on* attribute and every javascript: URL left on an element (text content does not count). */
function handlerAttributes(root) {
	return [...root.querySelectorAll('*')].flatMap((el) => [...el.attributes]
		.filter((a) => /^on/i.test(a.name) || /^\s*javascript:/i.test(a.value))
		.map((a) => `${el.tagName}.${a.name}`))
}

async function mount(props) {
	host = document.createElement('div')
	document.body.appendChild(host)
	const events = []
	app = createApp(NoticeHeader, { ...props, onUpdated: (v) => events.push(v) })
	app.mount(host)
	await nextTick()
	return { host, events }
}

function managerView(overrides = {}) {
	return {
		course_id: 42,
		body_md: EVIL,
		deadline_days: 10,
		reminder_offsets: null,
		published_at: null,
		active_assignees: 0,
		max_body_length: 20000,
		documents: [],
		...overrides,
	}
}

describe('NoticeHeader', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		for (const fn of [axios.get, axios.post, axios.put]) fn.mockReset()
		delete window.pwned
	})
	afterEach(() => {
		app?.unmount()
		host?.remove()
		app = null
	})

	it('renders the learners\' text sanitised: no script, no handler, no javascript: link, no remote image', async () => {
		const { host } = await mount({ courseId: 42, notice: { body_md: EVIL } })
		const body = host.querySelector('[data-test="notice-body-view"]')
		expect(body.querySelector('h1').textContent).toBe('Hausordnung')
		expect(body.querySelector('script')).toBeNull()
		expect(body.querySelector('img')).toBeNull()
		expect(handlerAttributes(body)).toEqual([])
		expect([...body.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual(['https://example.org'])
		expect(body.textContent, 'raw HTML is shown as text').toContain('<script>')
		expect(window.pwned).toBeUndefined()
	})

	it('sanitises the instructors\' preview the same way', async () => {
		const { host } = await mount({ courseId: 42, notice: managerView(), editable: true })
		expect(host.querySelector('[data-test="notice-body"]').value).toBe(EVIL)
		host.querySelector('[data-test="notice-mode-preview"]').click()
		await nextTick()
		const preview = host.querySelector('[data-test="notice-preview"]')
		expect(preview.querySelector('h1')).not.toBeNull()
		expect(preview.querySelector('script, img')).toBeNull()
		expect(handlerAttributes(preview)).toEqual([])
		expect([...preview.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual(['https://example.org'])
		expect(window.pwned).toBeUndefined()
	})

	it('names who is assigned but still has no access, only in a published notice', async () => {
		const pending = '[data-test="notice-pending-access"]'
		const { host } = await mount({ courseId: 42, notice: managerView({ published_at: 1765000000, active_assignees: 12, pending_access: 2 }), editable: true })
		expect(host.querySelector(pending).textContent).toContain('noch ohne Zugang: 2')
		app.unmount()
		host.remove()
		const again = await mount({ courseId: 42, notice: managerView({ published_at: 1765000000, active_assignees: 12, pending_access: 0 }), editable: true })
		expect(again.host.querySelector(pending)).toBeNull()
	})

	it('cannot publish a draft without a document', async () => {
		const { host } = await mount({ courseId: 42, notice: managerView(), editable: true })
		expect(host.querySelector('[data-test="notice-draft"]')).not.toBeNull()
		expect(host.querySelector('[data-test="notice-publish"]').disabled).toBe(true)
		expect(host.querySelector('[data-test="notice-publish-needs-document"]')).not.toBeNull()
	})

	it('publishes after a confirmation that names the number of people', async () => {
		axios.post.mockResolvedValue({ data: managerView({ published_at: 1765000000, documents: [{ document_id: 7 }] }) })
		const { host, events } = await mount({ courseId: 42, notice: managerView({ documents: [{ document_id: 7 }], active_assignees: 12 }), editable: true })
		host.querySelector('[data-test="notice-publish"]').click()
		await nextTick()
		expect(host.querySelector('[data-test="notice-publish-confirm"]').textContent).toContain('Betroffene Personen: 12')
		expect(axios.post).not.toHaveBeenCalled()
		host.querySelector('[data-test="notice-publish-yes"]').click()
		await vi.waitFor(() => expect(events).toHaveLength(1))
		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/notices/42/publish')
		expect(events[0].published_at).toBe(1765000000)
	})

	it('keeps unsaved text when the notice is reloaded after an upload, and publishes only saved text', async () => {
		host = document.createElement('div')
		document.body.appendChild(host)
		const state = reactive({ courseId: 42, editable: true, notice: managerView({ body_md: 'alt' }) })
		app = createApp({ render: () => h(NoticeHeader, state) })
		app.mount(host)
		await nextTick()
		const body = host.querySelector('[data-test="notice-body"]')
		body.value = 'neu getippt'
		body.dispatchEvent(new Event('input'))
		const days = host.querySelector('[data-test="notice-deadline"]')
		expect(days.value).toBe('10')

		// the parent reloads after the first upload: a document, and a deadline changed elsewhere
		state.notice = managerView({ body_md: 'alt', deadline_days: 14, documents: [{ document_id: 7 }] })
		await nextTick()
		expect(host.querySelector('[data-test="notice-body"]').value).toBe('neu getippt')
		expect(host.querySelector('[data-test="notice-deadline"]').value, 'an untouched field follows the server').toBe('14')
		expect(host.querySelector('[data-test="notice-publish"]').disabled).toBe(true)
		expect(host.querySelector('[data-test="notice-publish-needs-save"]')).not.toBeNull()
	})

	it('saves only what changed', async () => {
		axios.put.mockResolvedValue({ data: managerView({ deadline_days: 14 }) })
		const { host, events } = await mount({ courseId: 42, notice: managerView(), editable: true })
		const save = host.querySelector('[data-test="notice-save"]')
		expect(save.disabled).toBe(true)
		const days = host.querySelector('[data-test="notice-deadline"]')
		days.value = '14'
		days.dispatchEvent(new Event('input'))
		await nextTick()
		save.click()
		await vi.waitFor(() => expect(events).toHaveLength(1))
		expect(axios.put).toHaveBeenCalledWith('/apps/learning/api/notices/42', { deadline_days: 14 })
	})

	it('shows the server refusal in words', async () => {
		axios.put.mockRejectedValue({ response: { status: 400, data: { error: 'invalid_reminder_offsets' } } })
		const { host } = await mount({ courseId: 42, notice: managerView(), editable: true })
		const reminders = host.querySelector('[data-test="notice-reminders"]')
		reminders.value = '99'
		reminders.dispatchEvent(new Event('input'))
		await nextTick()
		host.querySelector('[data-test="notice-save"]').click()
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-error"]')).not.toBeNull())
		expect(host.querySelector('[data-test="notice-error"]').textContent).toContain('höchstens 5 Werte von 0 bis 60')
	})
	it('takes the server\'s spelling after a save, so the form is clean and the draft can be published', async () => {
		// the server stores reminder days sorted, without spaces, and a blank text as none
		axios.put.mockResolvedValue({ data: managerView({ body_md: null, reminder_offsets: '3,0', documents: [{ document_id: 7 }] }) })
		host = document.createElement('div')
		document.body.appendChild(host)
		const state = reactive({ courseId: 42, editable: true, notice: managerView({ body_md: 'alt', documents: [{ document_id: 7 }] }) })
		// as CourseTabLernraum does: the answer becomes the notice
		app = createApp({ render: () => h(NoticeHeader, { ...state, onUpdated: (v) => { state.notice = v } }) })
		app.mount(host)
		await nextTick()
		const reminders = host.querySelector('[data-test="notice-reminders"]')
		reminders.value = '0, 3'
		reminders.dispatchEvent(new Event('input'))
		const body = host.querySelector('[data-test="notice-body"]')
		body.value = '   '
		body.dispatchEvent(new Event('input'))
		await nextTick()
		expect(host.querySelector('[data-test="notice-publish"]').disabled).toBe(true)

		host.querySelector('[data-test="notice-save"]').click()
		await vi.waitFor(() => expect(state.notice.reminder_offsets).toBe('3,0'))
		await nextTick()
		expect(axios.put).toHaveBeenCalledWith('/apps/learning/api/notices/42', { body_md: '   ', reminder_offsets: '0, 3' })
		expect(host.querySelector('[data-test="notice-reminders"]').value).toBe('3,0')
		expect(host.querySelector('[data-test="notice-save"]').disabled, 'nothing left to save').toBe(true)
		expect(host.querySelector('[data-test="notice-publish-needs-save"]')).toBeNull()
		expect(host.querySelector('[data-test="notice-publish"]').disabled).toBe(false)
	})

	it('renders the learner\'s view of GET /me: the text and the due date, overdue after it passed', async () => {
		// the shape NoticeReportService::forLearner() sends (WP3)
		const me = { course_id: 42, body_md: 'Bitte lesen.', timezone: 'Europe/Berlin', published_at: 1_772_000_000, assigned_at: 1_772_000_000, overall: 'open', due_at: 1_772_900_000, documents: [] }
		const open = await mount({ courseId: 42, notice: me, now: 1_772_800_000 })
		expect(open.host.querySelector('[data-test="notice-body-view"]').textContent).toContain('Bitte lesen.')
		expect(open.host.querySelector('[data-test="notice-due"]').textContent).toContain('Bitte bis')
		expect(open.host.querySelector('[data-test="notice-body"]'), 'no editor for learners').toBeNull()
		app.unmount()
		host.remove()
		const late = await mount({ courseId: 42, notice: { ...me, overall: 'overdue' }, now: 1_773_000_000 })
		expect(late.host.querySelector('[data-test="notice-due"]').textContent).toContain('Überfällig seit')
	})

	it('says how many days are left, and "today" on the due day (Goal-gradient)', async () => {
		// due at the end of 25 Dec 2026 in Berlin
		const due = Math.floor(Date.parse('2026-12-25T22:59:59Z') / 1000)
		const me = { course_id: 42, body_md: '', timezone: 'Europe/Berlin', published_at: 1, assigned_at: 1, overall: 'open', due_at: due, documents: [] }
		const line = async (now) => {
			const { host: h2 } = await mount({ courseId: 42, notice: me, now })
			const text = h2.querySelector('[data-test="notice-due"]').textContent.trim()
			app.unmount()
			host.remove()
			return text
		}
		expect(await line(Math.floor(Date.parse('2026-12-15T08:00:00Z') / 1000))).toMatch(/^Bitte bis .+ bestätigen \(noch 10 Tage\)\.$/)
		expect(await line(Math.floor(Date.parse('2026-12-24T12:00:00Z') / 1000))).toMatch(/\(noch 1 Tag\)\.$/)
		expect(await line(Math.floor(Date.parse('2026-12-25T08:00:00Z') / 1000))).toMatch(/^Bitte bis heute, .+, bestätigen\.$/)
	})
})
